<?php

namespace App\Services\Carpool;

use App\Models\Carpool\CarpoolPlanOrder;
use App\Models\Carpool\CarpoolSetting;
use App\Models\Driver;
use App\Models\DriverSubscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\NotificationCenter;
use App\Services\RazorpayService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Carpool plans (Carpool.md P4): day-based, no commission, no auto-renew. Rows live in `driver_subscriptions`
 * (so the hourly sweep expires them) but are bought and read only here, never by the commercial wallet flow.
 *
 * Payment (W1) follows the driver wallet top-up exactly: a `carpool_plan_orders` row is saved before checkout,
 * and the app's verify call, the Razorpay webhook and the payments:reconcile-pending sweeper (both through
 * PaymentReconciliationService) all end in settle(), which is locked and idempotent.
 */
class CarpoolPlanService
{
    public function __construct(private RazorpayService $razorpay)
    {
    }

    /** Plans this driver may buy: carpool audience, their city, active now. */
    public function plansFor(Driver $driver)
    {
        return SubscriptionPlan::query()->carpool()
            ->where('city_id', $driver->city_id)
            ->where('is_active', true)
            ->orderBy('amount')
            ->get()
            ->filter(fn (SubscriptionPlan $p) => $p->isAvailableNow())
            ->values();
    }

    /**
     * The plan covering now, or null. A waiting plan counts from its stored start (the moment the plan
     * before it ends), so publishing has no gap until the hourly shared sweep marks it started
     * (Admin-Audit.md A-07, W4). When two rows cover now, the one that ends last wins.
     */
    public function activePlan(User $user): ?DriverSubscription
    {
        return $this->carpoolRows($user)
            ->where('starts_at', '<=', now())
            ->where('expires_at', '>', now())
            ->orderByDesc('expires_at')
            ->first();
    }

    /** The plan waiting to start (bought while another runs), or null once its start has come. */
    public function queuedPlan(User $user): ?DriverSubscription
    {
        return $this->carpoolRows($user)->where('is_queued', true)->where('starts_at', '>', now())->first();
    }

    /**
     * Carpool plan-ending push (W4; A-08, A-09): once per plan, plan_push_hours before it ends, in carpool
     * words, and nothing when the next plan is already waiting. The shared commercial reminder skips
     * carpool rows. Run by the hourly carpool:lifecycle job. Returns how many were sent.
     */
    public function notifyEnding(): int
    {
        $now = now();
        $sent = 0;
        $rows = DriverSubscription::query()
            ->where('status', DriverSubscription::STATUS_ACTIVE)
            ->whereNull('notified_expiry_at')
            ->where('starts_at', '<=', $now)
            ->whereBetween('expires_at', [$now, $now->copy()->addHours(CarpoolSetting::number('plan_push_hours'))])
            ->whereHas('plan', fn ($p) => $p->where('audience', SubscriptionPlan::AUDIENCE_CARPOOL))
            ->with('driver')->orderBy('id')->get();
        foreach ($rows as $sub) {
            if (! $sub->driver) {
                continue;
            }
            $nextWaiting = $this->carpoolRows($sub->driver)->where('id', '!=', $sub->id)
                ->where('expires_at', '>', $sub->expires_at)->exists();
            if (! $nextWaiting) {
                app(NotificationCenter::class)->notify(
                    $sub->driver,
                    'carpool_plan_ending',
                    'Your carpool plan ends soon',
                    'Your carpool plan ends on ' . CarpoolClock::local($sub->expires_at)->format('j M, g:i a')
                        . '. Buy your next plan to keep publishing carpools.',
                    ['subscription_id' => $sub->id, 'expires_at' => $sub->expires_at->toIso8601String(), 'link' => '/carpool-signup/plans'],
                );
                $sent++;
            }
            $sub->notified_expiry_at = $now;
            $sub->save();
        }

        return $sent;
    }

    /** The publish gate (M3 calls this). A plan is needed to publish; no free trial. */
    public function canPublish(User $user): bool
    {
        return $this->activePlan($user) !== null;
    }

    /**
     * Saves the order, then opens it at Razorpay (as DriverWalletController::topupRazorpay does). The price and
     * days are copied now, so a later plan edit never changes what the driver pays for.
     *
     * @return array<string, mixed>
     */
    public function createOrder(User $user, SubscriptionPlan $plan): array
    {
        $this->assertBuyable($user, $plan);
        if ($this->activePlan($user) && $this->queuedPlan($user)) {
            $this->fail('You already have a plan waiting to start. It starts when your current plan ends.');
        }

        $amount = round((float) $plan->amount, 2);

        return DB::transaction(function () use ($user, $plan, $amount) {
            $row = CarpoolPlanOrder::query()->create([
                'user_id' => $user->id,
                'subscription_plan_id' => $plan->id,
                'city_id' => $plan->city_id,
                'amount' => $amount,
                'days_count' => max(1, (int) $plan->days_count),
                'currency' => 'INR',
                'status' => CarpoolPlanOrder::STATUS_PENDING,
            ]);
            $order = $this->razorpay->createOrder(
                (int) round($amount * 100),
                'cpl_' . $user->id . '_' . $plan->id . '_' . now()->format('YmdHis'),
            );
            $row->razorpay_order_id = $order['order_id'];
            $row->save();

            return [
                'order_id' => $order['order_id'],
                'amount_paise' => $order['amount'],
                'amount' => $amount,
                'currency' => $order['currency'],
                'key_id' => config('services.razorpay.key_id'),
                'plan_id' => $plan->id,
                'plan_title' => $plan->title,
            ];
        });
    }

    /**
     * The app's confirmation after checkout (as verifyTopupRazorpay). Safe to call after the webhook or the
     * sweeper already settled the order: it then returns that plan.
     *
     * @return array{subscription: DriverSubscription, queued: bool}
     */
    public function verifyAndActivate(User $user, SubscriptionPlan $plan, string $orderId, string $paymentId, string $signature): array
    {
        $order = CarpoolPlanOrder::query()->where('user_id', $user->id)->where('razorpay_order_id', $orderId)->first();
        if (! $order) {
            abort(404, 'Plan order not found.');
        }
        if ((int) $order->subscription_plan_id !== (int) $plan->id) {
            $this->fail('This payment does not match the plan.');
        }
        if ($order->status === CarpoolPlanOrder::STATUS_SUCCESS && $order->subscription) {
            return ['subscription' => $order->subscription, 'queued' => (bool) $order->subscription->is_queued];
        }
        if (CarpoolPlanOrder::query()->where('razorpay_payment_id', $paymentId)->where('id', '!=', $order->id)->exists()) {
            $this->fail('This payment was already used.');
        }
        if (! $this->razorpay->verifyPaymentSignature($orderId, $paymentId, $signature)) {
            $order->status = CarpoolPlanOrder::STATUS_FAILED;
            $order->save();
            $this->fail('Payment could not be verified.');
        }
        // Not captured yet (or a different amount): leave the order waiting; the webhook or the sweeper settles it.
        $remote = $this->razorpay->fetchOrder($orderId);
        $paise = (int) round((float) $order->amount * 100);
        if (! $remote || $remote['amount'] !== $paise || $remote['amount_paid'] < $paise) {
            $this->fail('Payment is not complete yet.');
        }

        $sub = $this->settle($order, $paymentId, true)['subscription'];
        if (! $sub) {
            $this->fail('Payment could not be applied. Please contact support.');
        }

        return ['subscription' => $sub, 'queued' => (bool) $sub->is_queued];
    }

    /**
     * The one place a carpool plan order is settled, from the app, the webhook or the sweeper (as applyTopup).
     * Captured money always becomes a plan, exactly once: it starts now, or when the driver's last carpool plan
     * ends if one is running or waiting. A failure only marks a still-open order FAILED.
     *
     * @return array{action: string, subscription: ?DriverSubscription}
     */
    public function settle(CarpoolPlanOrder $order, string $paymentId, bool $captured): array
    {
        return DB::transaction(function () use ($order, $paymentId, $captured) {
            $locked = CarpoolPlanOrder::query()->lockForUpdate()->find($order->id);
            if (! $locked || $locked->status === CarpoolPlanOrder::STATUS_SUCCESS) {
                return ['action' => 'already_settled', 'subscription' => $locked?->subscription];
            }
            if (! $captured) {
                $locked->status = CarpoolPlanOrder::STATUS_FAILED;
                $locked->save();

                return ['action' => 'marked_failed', 'subscription' => null];
            }
            $user = $locked->user_id ? User::query()->whereKey($locked->user_id)->lockForUpdate()->first() : null;
            if (! $user) {
                return ['action' => 'no_user', 'subscription' => null];
            }

            $now = now();
            $lastEnd = $this->carpoolRows($user)->where('expires_at', '>', $now)->max('expires_at');
            $start = $lastEnd ? \Illuminate\Support\Carbon::parse($lastEnd) : $now->copy();
            $days = max(1, (int) $locked->days_count);
            $sub = DriverSubscription::query()->create([
                'subscription_plan_id' => $locked->subscription_plan_id,
                'driver_user_id' => $user->id,
                'city_id' => $locked->city_id,
                'vehicle_type_id' => null,
                'meter_type' => SubscriptionPlan::METER_DAYS,
                'amount_paid' => $locked->amount,
                'commission_percent' => 0,
                'pricing_model' => SubscriptionPlan::MODEL_SUBSCRIPTION,
                'payment_method' => 'upi',
                'payment_reference' => $paymentId,
                'razorpay_order_id' => $locked->razorpay_order_id,
                'razorpay_payment_id' => $paymentId,
                'days_count' => $days,
                'starts_at' => $start,
                'expires_at' => $start->copy()->addDays($days),
                'status' => DriverSubscription::STATUS_ACTIVE,
                'is_queued' => $start->greaterThan($now),
                'auto_renew' => false,
            ]);

            $locked->razorpay_payment_id = $paymentId;
            $locked->status = CarpoolPlanOrder::STATUS_SUCCESS;
            $locked->paid_at = $now;
            $locked->driver_subscription_id = $sub->id;
            $locked->save();

            return ['action' => 'confirmed', 'subscription' => $sub];
        });
    }

    private function assertBuyable(User $user, SubscriptionPlan $plan): void
    {
        $driver = Driver::query()->where('user_id', $user->id)->first();
        if (! $driver || ! $driver->isCarpool()) {
            $this->fail('Carpool plans are for carpool drivers.');
        }
        if ($driver->approval_status !== 'approved') {
            $this->fail('Your sign-up must be approved before you buy a plan.');
        }
        if ($plan->audience !== SubscriptionPlan::AUDIENCE_CARPOOL
            || (int) $plan->city_id !== (int) $driver->city_id
            || ! $plan->isAvailableNow()) {
            $this->fail('This plan is not available for you.');
        }
    }

    private function carpoolRows(User $user)
    {
        return DriverSubscription::query()
            ->where('driver_user_id', $user->id)
            ->where('status', DriverSubscription::STATUS_ACTIVE)
            ->whereHas('plan', fn ($p) => $p->where('audience', SubscriptionPlan::AUDIENCE_CARPOOL));
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['plan' => $message]);
    }
}

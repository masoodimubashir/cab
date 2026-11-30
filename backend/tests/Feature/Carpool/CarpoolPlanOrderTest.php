<?php

namespace Tests\Feature\Carpool;

use App\Models\Carpool\CarpoolPlanOrder;
use App\Models\City;
use App\Models\Driver;
use App\Models\DriverSubscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\PaymentReconciliationService;
use App\Services\RazorpayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/**
 * W1: a carpool plan is paid the way a driver wallet top-up is paid. The order row is saved before checkout,
 * and the app's verify call, the Razorpay webhook and the payments:reconcile-pending sweeper all settle it
 * through PaymentReconciliationService. Money that was captured always becomes a plan, exactly once.
 */
class CarpoolPlanOrderTest extends TestCase
{
    use RefreshDatabase;

    private City $city;
    private User $user;
    private SubscriptionPlan $plan;
    /** @var array<int, array{id: string, status: string, amount: int}> */
    private array $orderPayments = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->city = City::create(['name' => 'Order City', 'country_code' => 'IN']);
        $this->user = User::factory()->create(['phone' => '9990007001']);
        $this->user->addRole('driver');
        $driver = new Driver(['city_id' => $this->city->id, 'approval_status' => 'approved']);
        $driver->user_id = $this->user->id;
        $driver->driver_type = 'carpool';
        $driver->save();
        $this->plan = new SubscriptionPlan([
            'city_id' => $this->city->id, 'title' => 'Carpool 30 days', 'amount' => 199, 'meter_type' => 'days',
            'days_count' => 30, 'commission_percent' => 0, 'pricing_model' => 'subscription', 'is_active' => true,
        ]);
        $this->plan->audience = 'carpool';
        $this->plan->save();

        $mock = Mockery::mock(RazorpayService::class);
        $n = 0;
        $mock->shouldReceive('createOrder')->andReturnUsing(function ($paise) use (&$n) {
            $n++;

            return ['order_id' => 'order_cp_' . $n, 'amount' => $paise, 'currency' => 'INR'];
        });
        $mock->shouldReceive('verifyPaymentSignature')->andReturn(true);
        $mock->shouldReceive('verifyWebhookSignature')->andReturn(true);
        $mock->shouldReceive('fetchOrder')->andReturnUsing(fn ($id) => ['id' => $id, 'status' => 'paid', 'amount' => 19900, 'amount_paid' => 19900]);
        $mock->shouldReceive('fetchOrderPayments')->andReturnUsing(fn () => $this->orderPayments);
        $this->app->instance(RazorpayService::class, $mock);
    }

    private function order(): array
    {
        Sanctum::actingAs($this->user, ['act-as:driver']);

        return $this->postJson('/api/carpool/plan/upi/order', ['plan_id' => $this->plan->id])->assertOk()->json();
    }

    private function webhook(string $event, string $orderId, string $paymentId): void
    {
        $this->postJson('/api/payments/webhook/razorpay', [
            'event' => $event,
            'payload' => ['payment' => ['entity' => ['id' => $paymentId, 'order_id' => $orderId, 'status' => $event === 'payment.captured' ? 'captured' : 'failed']]],
        ])->assertOk();
    }

    public function test_the_order_is_saved_before_checkout_with_the_price_and_days(): void
    {
        $order = $this->order();

        $row = CarpoolPlanOrder::query()->sole();
        $this->assertSame($order['order_id'], $row->razorpay_order_id);
        $this->assertSame(CarpoolPlanOrder::STATUS_PENDING, $row->status);
        $this->assertSame($this->user->id, (int) $row->user_id);
        $this->assertSame($this->plan->id, (int) $row->subscription_plan_id);
        $this->assertEquals(199, (float) $row->amount);
        $this->assertSame(30, (int) $row->days_count);
        $this->assertSame(0, DriverSubscription::count());
    }

    public function test_the_webhook_gives_the_plan_when_the_app_never_comes_back(): void
    {
        $order = $this->order();
        $this->webhook('payment.captured', $order['order_id'], 'pay_wh_1');

        $sub = DriverSubscription::query()->sole();
        $this->assertSame('pay_wh_1', $sub->razorpay_payment_id);
        $this->assertSame(CarpoolPlanOrder::STATUS_SUCCESS, CarpoolPlanOrder::query()->sole()->status);
        $this->assertSame($sub->id, (int) CarpoolPlanOrder::query()->sole()->driver_subscription_id);

        // The app's verify arriving afterwards returns the same plan, and the webhook again changes nothing.
        $this->postJson('/api/carpool/plan/upi/verify', [
            'plan_id' => $this->plan->id, 'razorpay_order_id' => $order['order_id'],
            'razorpay_payment_id' => 'pay_wh_1', 'razorpay_signature' => 'sig',
        ])->assertCreated()->assertJsonPath('subscription.id', $sub->id);
        $this->webhook('payment.captured', $order['order_id'], 'pay_wh_1');
        $this->assertSame(1, DriverSubscription::count());
    }

    public function test_a_failed_payment_marks_the_order_failed_and_gives_nothing(): void
    {
        $order = $this->order();
        $this->webhook('payment.failed', $order['order_id'], 'pay_bad');

        $this->assertSame(CarpoolPlanOrder::STATUS_FAILED, CarpoolPlanOrder::query()->sole()->status);
        $this->assertSame(0, DriverSubscription::count());
    }

    public function test_the_sweeper_finds_a_payment_whose_webhook_was_lost(): void
    {
        $order = $this->order();
        CarpoolPlanOrder::query()->update(['updated_at' => now()->subMinutes(20)]);
        $this->orderPayments = [['id' => 'pay_lost', 'status' => 'captured', 'amount' => 19900]];

        $stats = app(PaymentReconciliationService::class)->reconcilePending();

        $this->assertSame(1, $stats['confirmed']);
        $this->assertSame('pay_lost', DriverSubscription::query()->sole()->razorpay_payment_id);
        $this->assertSame(CarpoolPlanOrder::STATUS_SUCCESS, CarpoolPlanOrder::query()->sole()->status);
    }

    public function test_the_saved_price_and_days_are_honoured_after_the_plan_is_edited(): void
    {
        $order = $this->order();
        $this->plan->update(['amount' => 499, 'days_count' => 7]);

        $this->webhook('payment.captured', $order['order_id'], 'pay_old_price');

        $sub = DriverSubscription::query()->sole();
        $this->assertEquals(199, (float) $sub->amount_paid);
        $this->assertSame(30, (int) $sub->days_count);
    }

    public function test_money_taken_while_a_plan_waits_still_becomes_a_plan(): void
    {
        $a = $this->order();
        $b = $this->order();
        $c = $this->order();
        $this->webhook('payment.captured', $a['order_id'], 'pay_a');
        $this->webhook('payment.captured', $b['order_id'], 'pay_b');
        // A third order was opened before the second was paid; its money must not be lost.
        $this->webhook('payment.captured', $c['order_id'], 'pay_c');

        $subs = DriverSubscription::query()->orderBy('starts_at')->get();
        $this->assertCount(3, $subs);
        $this->assertTrue($subs[1]->starts_at->equalTo($subs[0]->expires_at));
        $this->assertTrue($subs[2]->starts_at->equalTo($subs[1]->expires_at));
        $this->assertTrue((bool) $subs[2]->is_queued);
    }

    public function test_a_new_order_is_refused_while_a_plan_is_already_waiting(): void
    {
        $this->webhook('payment.captured', $this->order()['order_id'], 'pay_1');
        $this->webhook('payment.captured', $this->order()['order_id'], 'pay_2');

        Sanctum::actingAs($this->user, ['act-as:driver']);
        $this->postJson('/api/carpool/plan/upi/order', ['plan_id' => $this->plan->id])->assertStatus(422);
        $this->assertSame(2, CarpoolPlanOrder::count());
    }

    public function test_verify_needs_this_drivers_own_order(): void
    {
        $order = $this->order();
        $other = User::factory()->create(['phone' => '9990007002']);
        $other->addRole('driver');
        $d = new Driver(['city_id' => $this->city->id, 'approval_status' => 'approved']);
        $d->user_id = $other->id;
        $d->driver_type = 'carpool';
        $d->save();

        Sanctum::actingAs($other, ['act-as:driver']);
        $this->postJson('/api/carpool/plan/upi/verify', [
            'plan_id' => $this->plan->id, 'razorpay_order_id' => $order['order_id'],
            'razorpay_payment_id' => 'pay_x', 'razorpay_signature' => 'sig',
        ])->assertStatus(404);
        $this->assertSame(0, DriverSubscription::count());
    }
}

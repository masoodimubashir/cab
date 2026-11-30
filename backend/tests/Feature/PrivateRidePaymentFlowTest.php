<?php

namespace Tests\Feature;

use App\Models\DriverPayoutLedger;
use App\Models\OperatorSetting;
use App\Models\Payment;
use App\Models\Trip;
use App\Models\User;
use App\Services\RazorpayService;
use App\Services\TripStateMachineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/**
 * Private ride payments, cash and online (Mubi review 2026-11-30).
 *
 * ₹100 fare, 20% cash deposit, 10% commission, a flat ₹10 coupon:
 * - online: pay ₹90 at booking, nothing owed after the ride;
 * - cash: pay ₹20 deposit at booking, ₹70 cash to the driver, which only the
 *   driver confirms ("Cash received") or hands over to the app ("pay online").
 * - coupons apply once, at booking, and never come back as a balance.
 */
class PrivateRidePaymentFlowTest extends TestCase
{
    use RefreshDatabase;

    private int $cityId;
    private int $rideTypeId;
    private int $cvtId;
    private User $customer;
    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();

        $now = now();
        $this->cityId = DB::table('cities')->insertGetId([
            'name' => 'Pay Flow City', 'country_code' => 'IN', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->rideTypeId = DB::table('ride_types')->insertGetId([
            'name' => 'Mini', 'mode' => 'private', 'description' => 'Mini', 'sort_order' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $vehicleTypeId = DB::table('vehicle_types')->insertGetId([
            'name' => 'Mini', 'sort_order' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->cvtId = DB::table('city_vehicle_types')->insertGetId([
            'city_id' => $this->cityId, 'ride_type_id' => $this->rideTypeId, 'vehicle_type_id' => $vehicleTypeId,
            'display_name' => 'Mini', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        \App\Models\PricingRule::query()->create([
            'city_id' => $this->cityId, 'ride_type_id' => $this->rideTypeId, 'vehicle_type_id' => $vehicleTypeId,
            'city_vehicle_type_id' => $this->cvtId, 'base_fare' => 0, 'surge_multiplier' => 1,
            'commission_type' => 'percent', 'commission_percent' => 10, 'fixed_commission' => 0,
        ]);

        OperatorSetting::instance()->forceFill([
            'payment_online_enabled' => true,
            'payment_cash_enabled' => true,
            'cash_deposit_percent' => 20,
        ])->save();

        $this->customer = User::factory()->create();
        $this->customer->addRole('customer');
        $this->driver = User::factory()->create();
        $this->driver->addRole('driver');

        $this->mockRazorpay();
    }

    private function mockRazorpay(): void
    {
        $mock = Mockery::mock(RazorpayService::class);
        $mock->shouldReceive('createOrder')->andReturnUsing(
            fn ($amountPaise, $receipt) => ['order_id' => 'order_' . $amountPaise . '_' . bin2hex(random_bytes(5)), 'amount' => $amountPaise, 'currency' => 'INR']
        );
        $mock->shouldReceive('verifyPaymentSignature')->andReturn(true);
        $mock->shouldReceive('fetchOrder')->andReturn(['status' => 'created', 'amount_paid' => 0]);
        $this->app->instance(RazorpayService::class, $mock);
    }

    private function giveCoupon(string $title = 'SAVE10', float $flat = 10): int
    {
        $couponId = DB::table('coupons')->insertGetId([
            'city_id' => $this->cityId, 'title' => $title, 'benefit_type' => 'discount',
            'promo_type' => 'location_insensitive', 'discount_type' => 'flat',
            'discount_value' => $flat, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('coupon_assignments')->insertGetId([
            'coupon_id' => $couponId, 'user_id' => $this->customer->id, 'reason' => 'Test',
            'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Driver has accepted and the rider still has to pay to confirm. */
    private function acceptedTrip(float $fare = 100): Trip
    {
        return Trip::query()->create([
            'customer_id' => $this->customer->id,
            'driver_id' => $this->driver->id,
            'city_id' => $this->cityId,
            'ride_type_id' => $this->rideTypeId,
            'city_vehicle_type_id' => $this->cvtId,
            'status' => 'PAYMENT_PENDING',
            'estimated_fare' => $fare,
            'final_fare' => $fare,
            'currency' => 'INR',
            'pickup_lat' => 12.97, 'pickup_lng' => 77.59,
            'drop_lat' => 12.93, 'drop_lng' => 77.62,
        ]);
    }

    private function asCustomer(): void
    {
        Sanctum::actingAs($this->customer, ['act-as:customer']);
    }

    private function asDriver(?User $driver = null): void
    {
        Sanctum::actingAs($driver ?? $this->driver, ['act-as:driver']);
    }

    /** Runs the order + verify pair the customer app calls; returns the payment. */
    private function pay(Trip $trip, string $endpoint, array $body = []): Payment
    {
        $this->asCustomer();
        $order = $this->withHeaders(['Idempotency-Key' => 'o-' . uniqid('', true)])
            ->postJson("/api/trips/{$trip->id}/pay/{$endpoint}", $body)
            ->assertOk()
            ->json('razorpay.order_id');

        $id = $this->withHeaders(['Idempotency-Key' => 'v-' . uniqid('', true)])
            ->postJson("/api/trips/{$trip->id}/pay/razorpay/verify", [
                'razorpay_order_id' => $order,
                'razorpay_payment_id' => 'pay_' . substr(md5($order), 0, 10),
                'razorpay_signature' => 'sig',
            ])
            ->assertOk()
            ->json('payment.id');
        // withHeaders() sticks to later requests; a reused key would replay this response.
        $this->flushHeaders();

        return Payment::query()->findOrFail($id);
    }

    private function complete(Trip $trip): Trip
    {
        $machine = app(TripStateMachineService::class);
        foreach (['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'EN_ROUTE_DROP', 'ARRIVED_DROP', 'COMPLETED'] as $to) {
            $trip = $machine->transition($trip->fresh(), $to);
        }

        return $trip->fresh();
    }

    private function paymentDue(Trip $trip): array
    {
        $this->asCustomer();

        return $this->getJson("/api/trips/{$trip->id}/negotiation")->assertOk()->json('payment_due');
    }

    private function couponUsed(int $assignmentId): bool
    {
        return DB::table('coupon_assignments')->where('id', $assignmentId)->value('used_at') !== null;
    }

    public function test_online_coupon_ride_owes_nothing_after_completion(): void
    {
        $assignment = $this->giveCoupon();
        $trip = $this->acceptedTrip();

        $payment = $this->pay($trip, 'razorpay', ['coupon_title' => 'SAVE10']);
        $this->assertSame(90.0, (float) $payment->amount);
        $this->assertTrue($this->couponUsed($assignment));

        $trip = $this->complete($trip);

        $due = $this->paymentDue($trip);
        $this->assertEquals(0, $due['amount'], 'the coupon must not come back as a balance');
        $this->assertFalse($due['payable']);
        $this->assertFalse($due['cash_to_driver']);
    }

    public function test_cash_deposit_applies_the_coupon_to_the_cash_owed(): void
    {
        $assignment = $this->giveCoupon();
        $trip = $this->acceptedTrip();

        $this->asCustomer();
        $this->withHeaders(['Idempotency-Key' => 'dep-c'])
            ->postJson("/api/trips/{$trip->id}/pay/cash-deposit", ['coupon_title' => 'SAVE10'])
            ->assertOk()
            ->assertJsonPath('breakdown.deposit', 20)
            ->assertJsonPath('breakdown.discount', 10)
            ->assertJsonPath('breakdown.cash_balance_due', 70);
        $this->flushHeaders();

        $deposit = $this->pay($trip, 'cash-deposit', ['coupon_title' => 'SAVE10']);
        $this->assertSame(20.0, (float) $deposit->amount);
        $this->assertSame(10.0, (float) $deposit->discount_amount);
        $this->assertTrue($this->couponUsed($assignment));
        $this->assertSame('CONFIRMED', $trip->fresh()->status);

        $trip = $this->complete($trip);

        $due = $this->paymentDue($trip);
        $this->assertEquals(70, $due['amount']);
        $this->assertTrue($due['cash_to_driver']);
        $this->assertFalse($due['payable'], 'no Pay now button while the cash is with the driver');

        // The driver is credited the deposit and reimbursed the coupon.
        $this->assertEquals(20, DriverPayoutLedger::where('trip_id', $trip->id)->where('source', DriverPayoutLedger::SOURCE_ONLINE_DEPOSIT)->sum('amount'));
        $this->assertEquals(10, DriverPayoutLedger::where('trip_id', $trip->id)->where('source', DriverPayoutLedger::SOURCE_COUPON_REIMBURSEMENT)->sum('amount'));
    }

    public function test_only_the_driver_confirms_cash_and_only_once(): void
    {
        $trip = $this->acceptedTrip();
        $this->pay($trip, 'cash-deposit');
        $trip = $this->complete($trip);

        // The rider cannot mark the cash as paid themselves.
        $this->asCustomer();
        $this->postJson("/api/trips/{$trip->id}/pay/cash")->assertStatus(403);
        // Nor pay the cash balance online without the driver's say-so.
        $this->postJson("/api/trips/{$trip->id}/pay/razorpay")->assertStatus(409);

        // Another driver cannot confirm it.
        $other = User::factory()->create();
        $other->addRole('driver');
        $this->asDriver($other);
        $this->postJson("/api/trips/{$trip->id}/cash-received")->assertStatus(403);

        $this->asDriver();
        $this->postJson("/api/trips/{$trip->id}/cash-received")->assertOk()
            ->assertJsonPath('payment.amount', 80)
            ->assertJsonPath('payment.status', 'SUCCESS');
        $this->postJson("/api/trips/{$trip->id}/cash-received")->assertOk();

        $this->assertSame(1, Payment::where('trip_id', $trip->id)->where('provider', 'NONE')->count());
        $due = $this->paymentDue($trip);
        $this->assertEquals(0, $due['amount']);
        $this->assertFalse($due['cash_to_driver']);
    }

    public function test_driver_can_let_the_rider_pay_the_cash_balance_online(): void
    {
        $trip = $this->acceptedTrip();
        $this->pay($trip, 'cash-deposit');
        $trip = $this->complete($trip);

        $this->asDriver();
        $this->postJson("/api/trips/{$trip->id}/cash-pay-online")->assertOk();

        $due = $this->paymentDue($trip);
        $this->assertEquals(80, $due['amount']);
        $this->assertTrue($due['payable']);
        $this->assertFalse($due['cash_to_driver']);

        $balance = $this->pay($trip, 'razorpay');
        $this->assertSame(80.0, (float) $balance->amount);

        // The online balance reaches the driver's payout, once.
        $credited = DriverPayoutLedger::where('trip_id', $trip->id)->where('payment_id', $balance->id);
        $this->assertSame(1, $credited->count());
        $this->assertEquals(80, $credited->sum('amount'));

        $this->assertEquals(0, $this->paymentDue($trip)['amount']);
        // Once paid in the app, the driver can no longer record cash.
        $this->asDriver();
        $this->postJson("/api/trips/{$trip->id}/cash-received")->assertStatus(409);
    }

    public function test_coupons_are_refused_after_the_ride(): void
    {
        $this->giveCoupon();
        $trip = $this->acceptedTrip();
        $this->pay($trip, 'cash-deposit');
        $trip = $this->complete($trip);

        $this->asCustomer();
        $this->postJson("/api/trips/{$trip->id}/coupon-preview", ['coupon_title' => 'SAVE10'])->assertStatus(409);
    }

    public function test_zero_deposit_still_applies_the_coupon(): void
    {
        OperatorSetting::instance()->forceFill(['cash_deposit_percent' => 0])->save();
        $assignment = $this->giveCoupon();
        $trip = $this->acceptedTrip();

        $this->asCustomer();
        $this->withHeaders(['Idempotency-Key' => 'dep-zero'])
            ->postJson("/api/trips/{$trip->id}/pay/cash-deposit", ['coupon_title' => 'SAVE10'])
            ->assertOk()
            ->assertJsonPath('deposit_required', false)
            ->assertJsonPath('cash_balance_due', 90);
        $this->flushHeaders();

        $this->assertTrue($this->couponUsed($assignment));
        $this->assertSame('CONFIRMED', $trip->fresh()->status);

        $trip = $this->complete($trip);
        $due = $this->paymentDue($trip);
        $this->assertEquals(90, $due['amount']);
        $this->assertTrue($due['cash_to_driver']);

        $this->asDriver();
        $this->postJson("/api/trips/{$trip->id}/cash-received")->assertOk()->assertJsonPath('payment.amount', 90);
    }

    public function test_driver_summary_shows_the_cash_left_after_deposit_and_coupon(): void
    {
        $this->giveCoupon();
        $trip = $this->acceptedTrip();
        $this->pay($trip, 'cash-deposit', ['coupon_title' => 'SAVE10']);
        $machine = app(TripStateMachineService::class);
        foreach (['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'EN_ROUTE_DROP', 'ARRIVED_DROP'] as $to) {
            $machine->transition($trip->fresh(), $to);
        }

        $this->asDriver();
        $this->patchJson("/api/trips/{$trip->id}/driver-progress", ['status' => 'COMPLETED'])
            ->assertOk()
            ->assertJsonPath('balance_due', 70);
    }
}

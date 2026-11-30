<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Trip;

/**
 * What a private ride has paid and still owes, in one place.
 *
 * A coupon counts as paid: it was taken off the fare at booking, so it must
 * never come back as a balance. A customer-borne gateway fee is not fare, so it
 * never counts toward what the ride cost.
 */
class TripBalanceService
{
    /** Fare already covered: money captured plus coupon discounts. */
    public function paidTowardFare(Trip $trip): float
    {
        return round((float) Payment::query()
            ->where('trip_id', $trip->id)
            ->whereIn('status', ['SUCCESS', 'REFUNDED'])
            ->get(['amount', 'gateway_fee_amount', 'discount_amount'])
            ->sum(fn (Payment $p) => max(0.0, (float) $p->amount - (float) $p->gateway_fee_amount)
                + max(0.0, (float) $p->discount_amount)), 2);
    }

    /** What is still owed on the final fare. */
    public function due(Trip $trip): float
    {
        return round(max(0.0, (float) ($trip->final_fare ?? 0) - $this->paidTowardFare($trip)), 2);
    }

    public function isCashRide(Trip $trip): bool
    {
        return strtolower((string) ($trip->payment_method ?? '')) === 'cash';
    }

    /**
     * A finished cash ride whose rest is owed to the driver in cash, and the
     * driver has not handed it over to the app ("Customer will pay online").
     */
    public function cashOwedToDriver(Trip $trip): bool
    {
        return $trip->status === 'COMPLETED'
            && $this->isCashRide($trip)
            && $trip->cash_balance_online_at === null
            && $this->due($trip) > 0;
    }
}

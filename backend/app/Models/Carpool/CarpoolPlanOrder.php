<?php

namespace App\Models\Carpool;

use App\Models\DriverSubscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One carpool plan purchase (W1), the carpool twin of `WalletTopup`: saved PENDING before checkout, then
 * SUCCESS (with the plan it gave) or FAILED. Settled only by CarpoolPlanService::settle().
 */
class CarpoolPlanOrder extends Model
{
    public const STATUS_PENDING = 'PENDING';
    public const STATUS_SUCCESS = 'SUCCESS';
    public const STATUS_FAILED = 'FAILED';

    protected $fillable = [
        'user_id', 'subscription_plan_id', 'city_id', 'amount', 'days_count', 'currency', 'status',
        'razorpay_order_id', 'razorpay_payment_id', 'driver_subscription_id', 'paid_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'days_count' => 'integer',
        'paid_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(DriverSubscription::class, 'driver_subscription_id');
    }
}

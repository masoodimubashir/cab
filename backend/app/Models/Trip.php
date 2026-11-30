<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'customer_id',
    'is_for_other',
    'booked_for_name',
    'booked_for_phone',
    'start_otp',
    'start_otp_expires_at',
    'driver_id',
    'city_id',
    'scope',
    'fleet_id',
    'dispatched_by_admin_id',
    'ride_type_id',
    'vehicle_type_id',
    'requested_vehicle_type_id',
    'city_vehicle_type_id',
    'outstation_package_id',
    'route_id',
    'route_departure_id',
    'pricing_rule_id',
    'status',
    'estimated_fare',
    'final_fare',
    'commission_percent',
    'commission_amount',
    'currency',
    'payment_method',
    'pickup_address',
    'pickup_lat',
    'pickup_lng',
    'drop_address',
    'drop_lat',
    'drop_lng',
    'stops',
    'is_round_trip',
    'driver_notes',
    'is_manual_dispatch',
    'scheduled_at',
    'scheduled_dispatch_started_at',
    'cancelled_reason',
    'cancelled_at',
    'cancellation_fee_amount',
    'waiting_charge_amount',
    'toll_amount',
    'tip_amount',
    'no_show_by',
    'negotiation_started_at',
    'confirmed_at',
    'assigned_at',
    'en_route_pickup_at',
    'arrived_pickup_at',
    'en_route_drop_at',
    'arrived_drop_at',
    'completed_at',
])]
class Trip extends Model
{
    use HasFactory, SoftDeletes;

    public const ACTIVE_DRIVER_STATUSES = [
        'PAYMENT_PENDING',
        'ASSIGNED',
        'EN_ROUTE_PICKUP',
        'ARRIVED_PICKUP',
        'EN_ROUTE_DROP',
        'ARRIVED_DROP',
    ];

    public const PRE_ASSIGN_STATUSES = ['NEGOTIATION'];

    public const TERMINAL_STATUSES = ['COMPLETED', 'CANCELLED'];

    public function getPickupAddressAttribute($value): ?string
    {
        return $this->fixedEndpointDisplayName('origin', 'pickup') ?: $value;
    }

    public function getDropAddressAttribute($value): ?string
    {
        return $this->fixedEndpointDisplayName('dest', 'drop') ?: $value;
    }

    private function fixedEndpointDisplayName(string $endpoint, string $point): ?string
    {
        if (!$this->route_id || $this->route?->mode !== 'fixed') return null;
        // A passenger-specific pin or changed drop must never acquire the
        // corridor endpoint's label just because it belongs to that route.
        $route = $this->route;
        $lat = $this->getAttribute($point.'_lat');
        $lng = $this->getAttribute($point.'_lng');
        $endpointLat = $route->getAttribute($endpoint.'_lat');
        $endpointLng = $route->getAttribute($endpoint.'_lng');
        if ($lat === null || $lng === null || $endpointLat === null || $endpointLng === null
            || abs((float) $lat - (float) $endpointLat) > 0.00001
            || abs((float) $lng - (float) $endpointLng) > 0.00001) return null;
        return $route->getAttribute($endpoint.'_name');
    }

    /**
     * A driver is "busy" (cannot take another trip) once they hold a trip in any
     * of these — CONFIRMED (bound/pre-assigned, not yet accepted) through the
     * active leg. The single source of truth for every driver-eligibility / busy
     * filter, so private and shared dispatch can never disagree (which would
     * double-book a driver).
     */
    public const DRIVER_BUSY_STATUSES = [
        'PAYMENT_PENDING',
        'CONFIRMED',
        'ASSIGNED',
        'EN_ROUTE_PICKUP',
        'ARRIVED_PICKUP',
        'EN_ROUTE_DROP',
        'ARRIVED_DROP',
    ];

    public static function isActiveStatus(string $status): bool
    {
        return in_array($status, self::ACTIVE_DRIVER_STATUSES, true)
            || in_array($status, self::PRE_ASSIGN_STATUSES, true);
    }

    /**
     * Whether tolls are enabled for this trip's city (CitySetting toll_mode).
     * Drives the driver app hiding the end-of-ride toll box when tolls are off;
     * the server ignores a declared toll in that case regardless.
     */
    public function tollsEnabled(): bool
    {
        return $this->city_id
            ? CitySetting::query()->where('city_id', $this->city_id)->value('toll_mode') === 'yes'
            : false;
    }

    protected $casts = [
        'cash_balance_online_at' => 'datetime',
        'pickup_lat' => 'float',
        'pickup_lng' => 'float',
        'drop_lat' => 'float',
        'drop_lng' => 'float',
        'estimated_fare' => 'float',
        'final_fare' => 'float',
        'commission_percent' => 'float',
        'commission_amount' => 'float',
        'stops' => 'array',
        'is_for_other' => 'boolean',
        'start_otp_expires_at' => 'datetime',
        'is_round_trip' => 'boolean',
        'is_manual_dispatch' => 'boolean',
        'scheduled_at' => 'datetime',
        'scheduled_dispatch_started_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'cancellation_fee_amount' => 'float',
        'waiting_charge_amount' => 'float',
        'toll_amount' => 'float',
        'tip_amount' => 'float',
        'negotiation_started_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'assigned_at' => 'datetime',
        'en_route_pickup_at' => 'datetime',
        'arrived_pickup_at' => 'datetime',
        'en_route_drop_at' => 'datetime',
        'arrived_drop_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    /**
     * The start-ride OTP is never auto-serialized to any client (the shared
     * trip payloads reach the driver too). It is surfaced only to the trip
     * owner via the dedicated TripsController::customerStartOtp() endpoint.
     */
    protected $hidden = ['start_otp'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    /**
     * Rider name the assigned driver should see: the friend's on a "booked for
     * a friend" trip, else the account holder's. Computed, never auto-appended
     * (only emitted where a controller opts in via appendDriverRiderContact()).
     */
    public function getCustomerNameAttribute(): ?string
    {
        return $this->booked_for_name ?: $this->customer?->name;
    }

    /** Rider phone the assigned driver should call (friend's, else booker's). */
    public function getCustomerPhoneAttribute(): ?string
    {
        return $this->booked_for_phone ?: $this->customer?->phone;
    }

    /**
     * Rider avatar url for driver-facing responses: only returned when booking
     * for self. When booked for someone else (is_for_other), returns null so
     * the account holder's avatar is not mistakenly shown.
     */
    public function getCustomerAvatarUrlAttribute(): ?string
    {
        if ($this->is_for_other) {
            return null;
        }

        $path = $this->customer?->avatar_path;
        if (!$path) {
            return null;
        }

        return str_starts_with($path, 'http')
            ? $path
            : url('/storage/' . ltrim($path, '/'));
    }

    /**
     * Prepare this trip for a DRIVER-facing response: attach the friend-aware
     * rider name + phone + avatar (suppressed if for someone else), and hide
     * the booker's raw user relation so their real number never leaks for a for-friend trip.
     */
    public function appendDriverRiderContact(): static
    {
        $this->loadMissing('customer:id,name,phone,avatar_path');
        return $this->append(['customer_name', 'customer_phone', 'customer_avatar_url'])->makeHidden('customer');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function rideType(): BelongsTo
    {
        return $this->belongsTo(RideType::class, 'ride_type_id');
    }

    public function cityVehicleType(): BelongsTo
    {
        return $this->belongsTo(CityVehicleType::class, 'city_vehicle_type_id');
    }

    public function vehicleType(): BelongsTo
    {
        return $this->belongsTo(VehicleType::class, 'vehicle_type_id');
    }

    /** Shared-ride corridor/line this trip runs (null for private trips). */
    public function route(): BelongsTo
    {
        return $this->belongsTo(Route::class, 'route_id');
    }

    /** Shared-ride departure this trip is the vehicle journey for. */
    public function routeDeparture(): BelongsTo
    {
        return $this->belongsTo(RouteDeparture::class, 'route_departure_id');
    }

    /** Passengers on this vehicle journey (shared rides only). */
    public function seatReservations(): HasMany
    {
        return $this->hasMany(SeatReservation::class, 'trip_id');
    }

    /** A shared (fixed/shuttle) journey carries a departure; private trips don't. */
    public function isShared(): bool
    {
        return $this->route_departure_id !== null;
    }

    /**
     * Is this user a rider on the trip? For a private trip that's the single
     * customer; for a shared journey (no single customer) it's anyone holding a
     * non-cancelled seat. Used by the live-location / messaging / SOS guards so
     * they work for both ride types.
     */
    public function isParticipant(?int $userId): bool
    {
        if ($userId === null) {
            return false;
        }
        if ($this->customer_id !== null && (int) $this->customer_id === $userId) {
            return true;
        }
        if ($this->route_departure_id !== null) {
            return $this->seatReservations()
                ->where('customer_id', $userId)
                ->whereIn('status', SeatReservation::ACTIVE_STATUSES) // booked/confirmed/boarded only
                ->exists();
        }
        return false;
    }

    public function fleet(): BelongsTo
    {
        return $this->belongsTo(Fleet::class, 'fleet_id');
    }

    public function dispatchedByAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispatched_by_admin_id');
    }

    public function pricingRule(): BelongsTo
    {
        return $this->belongsTo(PricingRule::class, 'pricing_rule_id');
    }

    public function fareNegotiation(): HasOne
    {
        return $this->hasOne(FareNegotiation::class, 'trip_id');
    }

    public function tripAssignments(): HasMany
    {
        return $this->hasMany(TripAssignment::class, 'trip_id');
    }

    public function shareLink(): HasOne
    {
        return $this->hasOne(TripShareLink::class, 'trip_id');
    }

    public function driverLocations(): HasMany
    {
        return $this->hasMany(DriverLocation::class, 'trip_id');
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class, 'trip_id');
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class, 'trip_id');
    }

    public function rating(): HasOne
    {
        return $this->hasOne(Rating::class, 'trip_id');
    }

    public function safetyEvents(): HasMany
    {
        return $this->hasMany(SafetyEvent::class, 'trip_id');
    }

}

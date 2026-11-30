<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CL-098: rules that were fixed in config/carpool.php become admin settings (Carpool > Settings), plus the
 * settings for the client items: how long people see chat messages (item 3) and the suggested carpools on
 * the rider's Home (item 1). The columns start empty: CarpoolSetting::number() then uses the starting value in
 * config/carpool.php, so nothing changes on deploy; once an admin saves Carpool > Settings, the saved value is used.
 */
return new class extends Migration
{
    /** column => config key holding the starting value */
    private const COLUMNS = [
        'chat_visible_days' => 'carpool.chat_visible_days',
        'suggest_radius_m' => 'carpool.suggest_radius_m',
        'suggest_hours' => 'carpool.suggest_hours',
        'suggest_max' => 'carpool.suggest_max',
        'pickup_max_distance_m' => 'carpool.pickup_max_distance_m',
        'min_ride_m' => 'carpool.min_ride_m',
        'seats_max' => 'carpool.seats_max',
        'delay_minutes' => 'carpool.delay_minutes',
        'code_max_attempts' => 'carpool.code_max_attempts',
        'code_lock_minutes' => 'carpool.code_lock_minutes',
        'message_max_chars' => 'carpool.message_max_chars',
        'messages_per_minute' => 'carpool.messages_per_minute',
        'rating_min_count' => 'carpool.rating_min_count',
        'changed_notice_hours' => 'carpool.changed_notice_hours',
    ];

    public function up(): void
    {
        // Empty on purpose: while a column is empty the starting value in config is used and shown in the admin
        // screen; the first save from Carpool > Settings stores the admin's value.
        Schema::table('carpool_settings', function (Blueprint $table) {
            foreach (array_keys(self::COLUMNS) as $column) {
                $table->unsignedInteger($column)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('carpool_settings', function (Blueprint $table) {
            $table->dropColumn(array_keys(self::COLUMNS));
        });
    }
};

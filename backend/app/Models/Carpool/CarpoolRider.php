<?php

namespace App\Models\Carpool;

use Illuminate\Database\Eloquent\Model;

/**
 * Carpool facts about a rider that don't belong in the shared users table (CL-098).
 *
 * @property int $user_id
 * @property \Illuminate\Support\Carbon|null $photo_asked_at
 */
class CarpoolRider extends Model
{
    protected $fillable = ['user_id', 'photo_asked_at'];

    protected $casts = ['photo_asked_at' => 'datetime'];

    /**
     * Client item 2: the profile photo is optional and asked for once. Returns true the first time it is
     * called for a rider (and records it), false every time after.
     */
    public static function askForPhotoOnce(int $userId): bool
    {
        $row = static::query()->firstOrCreate(['user_id' => $userId]);
        if ($row->photo_asked_at) {
            return false;
        }
        $row->photo_asked_at = now();
        $row->save();

        return true;
    }
}

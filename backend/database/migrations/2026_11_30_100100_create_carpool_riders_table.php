<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CL-098, client item 2: the rider's profile photo is optional and asked for once. This carpool-only row
 * remembers that the rider was asked, so the shared users table stays untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carpool_riders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->timestamp('photo_asked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carpool_riders');
    }
};

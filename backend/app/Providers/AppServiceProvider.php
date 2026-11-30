<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Broadcasting routes are wired in bootstrap/app.php via ->withBroadcasting()
        // so the channels file loads with the right middleware. Don't call
        // Broadcast::routes() again here — once the route is registered it can't
        // be redefined, and a duplicate call silently no-ops.

        \App\Services\Dev\DevHub::applyTime();

        RateLimiter::for('otp', function (Request $request) {
            $key = 'otp:' . ($request->ip() ?? 'unknown');
            return [Limit::perMinute(5)->by($key)];
        });

        // Carpool: actions that create things, per person. The numbers live in config/carpool.php.
        RateLimiter::for('carpool-write', function (Request $request) {
            return [Limit::perMinute((int) config('carpool.rate_limit_write_per_minute', 20))->by('carpool-write:' . ($request->user()?->id ?: $request->ip()))];
        });
        RateLimiter::for('carpool-search', function (Request $request) {
            return [Limit::perMinute((int) config('carpool.rate_limit_search_per_minute', 60))->by('carpool-search:' . ($request->user()?->id ?: $request->ip()))];
        });

        RateLimiter::for('fare-estimates', function (Request $request) {
            $user = $request->user('sanctum');
            return Limit::perMinute(60)->by($user ? 'user:' . $user->id : 'ip:' . $request->ip());
        });

        RateLimiter::for('booking', function (Request $request) {
            $userId = optional($request->user())->id;
            $key = 'booking:' . ($userId ?: $request->ip());
            return [Limit::perMinute(15)->by((string) $key)];
        });

        RateLimiter::for('location', function (Request $request) {
            // Shared bucket across /drivers/location (10s presence),
            // /trips/{id}/location (5s trip), and /trips/{id}/customer-location
            // (5s customer). Steady-state on an active trip is ~18 req/min per
            // user; the bump to 300/min covers brief GPS bursts, hot-reloads
            // during dev, and a parallel customer stream without blocking.
            // TripTrackingController already enforces a 5s server-side minimum
            // before persisting, so this only guards against outright spam.
            $userId = optional($request->user())->id;
            $key = 'location:' . ($userId ?: $request->ip());
            return [Limit::perMinute(300)->by((string) $key)];
        });

        RateLimiter::for('webhooks', function (Request $request) {
            return [Limit::perMinute(120)->by('webhook:' . ($request->ip() ?? 'unknown'))];
        });
    }
}

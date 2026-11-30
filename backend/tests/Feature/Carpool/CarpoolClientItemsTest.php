<?php

namespace Tests\Feature\Carpool;

use App\Models\Carpool\CarpoolConversation;
use App\Models\Carpool\CarpoolListing;
use App\Models\Carpool\CarpoolRider;
use App\Models\Carpool\CarpoolSetting;
use App\Models\Carpool\CarpoolVehicle;
use App\Models\City;
use App\Models\Driver;
use App\Models\ManagerRole;
use App\Models\User;
use App\Services\Carpool\CarpoolClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * CL-098, client items 1 to 3 and the rules moved from config into admin settings:
 * 1 suggested carpools on the rider's Home, 2 the rider photo is optional and asked once,
 * 3 people see a finished chat's messages for chat_visible_days, admin keeps them for chat_retention_days.
 */
class CarpoolClientItemsTest extends TestCase
{
    use RefreshDatabase;

    private City $city;
    private User $driverUser;
    private Driver $driver;

    /** About a quarter and three quarters along the test route, each ~100 m off it. */
    private const FROM = ['from_lat' => 34.0859, 'from_lng' => 74.7875];
    private const TO = ['to_lat' => 34.1159, 'to_lng' => 74.8225];
    /** On the test route (a quarter along), and about 5.5 km away from it. */
    private const ON_ROUTE = ['lat' => 34.085, 'lng' => 74.7875];
    private const FAR = ['lat' => 34.05, 'lng' => 74.85];

    protected function setUp(): void
    {
        parent::setUp();
        CarpoolSetting::current()->update(['enabled' => true]);
        $this->city = City::create(['name' => 'Join City', 'country_code' => 'IN']);
        $this->driverUser = User::factory()->create(['phone' => '9990004001', 'name' => 'Imran Bhat']);
        $this->driverUser->addRole('driver');
        $this->driver = new Driver(['city_id' => $this->city->id, 'approval_status' => 'approved', 'vehicle_reg_no' => 'JK01AB4521']);
        $this->driver->user_id = $this->driverUser->id;
        $this->driver->driver_type = 'carpool';
        $this->driver->save();
        $car = new CarpoolVehicle(['make' => 'Maruti', 'model' => 'Swift', 'colour' => 'White', 'plate' => 'JK01AB4521', 'seats' => 4]);
        $car->driver_id = $this->driver->id;
        $car->save();
    }

    private function listing(array $over = []): CarpoolListing
    {
        $line = [];
        for ($i = 0; $i <= 20; $i++) {
            $line[] = [34.07 + 0.06 * $i / 20, 74.77 + 0.07 * $i / 20];
        }
        $fill = array_diff_key($over, array_flip(['status', 'seats_taken', 'city_id']));
        $l = new CarpoolListing(array_merge([
            'start_lat' => 34.07, 'start_lng' => 74.77, 'start_name' => 'Bemina Bypass', 'start_address' => 'Bemina, Srinagar',
            'end_lat' => 34.13, 'end_lng' => 74.84, 'end_name' => 'Kashmir University', 'end_address' => 'Hazratbal, Srinagar',
            'route_summary' => 'Via Rajbagh', 'route_polyline' => $line, 'distance_m' => 10500, 'duration_s' => 1440,
            'min_lat' => 34.07, 'max_lat' => 34.13, 'min_lng' => 74.77, 'max_lng' => 74.84,
            'departs_at' => now()->addHours(3),
            'seats_total' => 4, 'price_per_seat' => 60, 'is_free' => false, 'accepting_requests' => true,
        ], $fill));
        $l->driver_id = $this->driver->id;
        $l->vehicle_id = $this->driver->carpoolVehicle->id;
        $l->city_id = $over['city_id'] ?? $this->city->id;
        $l->status = $over['status'] ?? CarpoolListing::STATUS_PUBLISHED;
        $l->seats_taken = $over['seats_taken'] ?? 0;
        $l->save();

        return $l;
    }

    private function rider(string $phone, bool $photo = true): User
    {
        return User::factory()->create(['phone' => $phone, 'name' => 'Bilal Khan', 'avatar_path' => $photo ? 'avatars/test.jpg' : null]);
    }

    /** @return array<string, mixed> the join body with the carpool page's suggested pickup and drop */
    private function joinBody(CarpoolListing $l): array
    {
        $s = $this->getJson("/api/carpool/rides/{$l->id}?" . http_build_query(self::FROM + self::TO + ['seats' => 1]))->json('data.suggested');

        return ['seats' => 1, 'pickup' => $s['pickup'] + ['name' => 'Rajbagh'], 'drop' => $s['drop'] + ['name' => 'Nigeen']];
    }

    private function suggestions(array $at, ?int $cityId = null): \Illuminate\Testing\TestResponse
    {
        return $this->getJson('/api/carpool/suggestions?' . http_build_query($at + ($cityId ? ['city_id' => $cityId] : [])))->assertOk();
    }

    private function settingsSet(array $values): void
    {
        $row = CarpoolSetting::query()->firstOrFail();
        $row->fill($values)->save();
    }

    private function admin(): void
    {
        $role = ManagerRole::query()->firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::factory()->create(['manager_role_id' => $role->id, 'manager_all_cities' => true]);
        $admin->addRole('admin');
        Sanctum::actingAs($admin, ['act-as:admin']);
    }

    private function patchSettings(array $body): \Illuminate\Testing\TestResponse
    {
        $body['version'] = $this->getJson('/api/admin/carpool/settings')->json('data.version');

        return $this->patchJson('/api/admin/carpool/settings', $body);
    }

    // ---- 1. Suggested carpools ----

    public function test_suggestions_show_carpools_whose_route_passes_near_the_rider_nearest_first(): void
    {
        $this->settingsSet(['suggest_radius_m' => 1000, 'suggest_hours' => 24, 'suggest_max' => 5]);
        $soon = $this->listing(['start_name' => 'Soon']);
        $later = $this->listing(['start_name' => 'Later', 'departs_at' => now()->addHours(20)]);
        $tooLate = $this->listing(['departs_at' => now()->addHours(30)]);
        $full = $this->listing(['seats_taken' => 4]);
        $off = $this->listing(['accepting_requests' => false]);
        Sanctum::actingAs($this->rider('9990009001'));

        $r = $this->suggestions(self::ON_ROUTE)->assertJsonPath('kind', 'near')->assertJsonPath('radius_m', 1000)->assertJsonPath('hours', 24);
        $ids = array_column($r->json('results'), 'id');
        $this->assertSame([$soon->id, $later->id], $ids);
        $this->assertNotContains($tooLate->id, $ids);
        $this->assertNotContains($full->id, $ids);
        $this->assertNotContains($off->id, $ids);
        $this->assertLessThan(1000, $r->json('results.0.distance_m'));
        $this->assertSame('Soon', $r->json('results.0.start.name'));

        // The admin's numbers decide: one at most, and a longer look-ahead brings the later one in.
        $this->settingsSet(['suggest_max' => 1]);
        $this->assertCount(1, $this->suggestions(self::ON_ROUTE)->json('results'));
        $this->settingsSet(['suggest_max' => 5, 'suggest_hours' => 48]);
        $this->assertContains($tooLate->id, array_column($this->suggestions(self::ON_ROUTE)->json('results'), 'id'));
    }

    public function test_with_nothing_near_suggestions_fall_back_to_the_soonest_in_the_riders_city(): void
    {
        $this->settingsSet(['suggest_radius_m' => 1000, 'suggest_hours' => 24, 'suggest_max' => 5]);
        $other = City::create(['name' => 'Other City', 'country_code' => 'IN']);
        $second = $this->listing(['departs_at' => now()->addHours(5)]);
        $first = $this->listing(['departs_at' => now()->addHours(2)]);
        $elsewhere = $this->listing(['city_id' => $other->id]);
        Sanctum::actingAs($this->rider('9990009002'));

        $r = $this->suggestions(self::FAR, $this->city->id)->assertJsonPath('kind', 'city');
        $this->assertSame([$first->id, $second->id], array_column($r->json('results'), 'id'));
        $this->assertNull($r->json('results.0.distance_m'));
        $this->assertNotContains($elsewhere->id, array_column($r->json('results'), 'id'));

        // A wider radius (admin) turns the same place into a "near" answer.
        $this->settingsSet(['suggest_radius_m' => 10000]);
        $this->suggestions(self::FAR, $this->city->id)->assertJsonPath('kind', 'near');

        // No city given and nothing near: nothing.
        $this->settingsSet(['suggest_radius_m' => 1000]);
        $this->suggestions(self::FAR)->assertJsonPath('kind', null)->assertJsonCount(0, 'results');
    }

    public function test_suggestions_leave_out_the_riders_own_and_already_asked_carpools_and_respect_the_switch(): void
    {
        $this->settingsSet(['suggest_radius_m' => 1000, 'suggest_hours' => 24, 'suggest_max' => 5]);
        $l = $this->listing();
        $rider = $this->rider('9990009003');
        Sanctum::actingAs($rider);
        $this->postJson("/api/carpool/rides/{$l->id}/join", $this->joinBody($l))->assertCreated();
        $this->suggestions(self::ON_ROUTE, $this->city->id)->assertJsonCount(0, 'results');

        // The driver doesn't see their own carpool.
        Sanctum::actingAs($this->driverUser);
        $this->suggestions(self::ON_ROUTE, $this->city->id)->assertJsonCount(0, 'results');

        // Carpool switched off: nothing, and no error.
        CarpoolSetting::current()->update(['enabled' => false]);
        Sanctum::actingAs($this->rider('9990009004'));
        $this->suggestions(self::ON_ROUTE, $this->city->id)->assertJsonPath('kind', null);
    }

    // ---- 2. Optional rider photo, asked once ----

    public function test_a_rider_without_a_photo_is_asked_once_then_can_join_without_one(): void
    {
        $a = $this->listing();
        $b = $this->listing(['departs_at' => now()->addDays(2)]);
        $rider = $this->rider('9990009010', photo: false);
        Sanctum::actingAs($rider);

        $this->postJson("/api/carpool/rides/{$a->id}/join", $this->joinBody($a))->assertStatus(422)->assertJsonValidationErrors('photo');
        $this->assertNotNull(CarpoolRider::query()->where('user_id', $rider->id)->value('photo_asked_at'));
        // Skip: the same request goes through without a photo, and later requests are never asked again.
        $this->postJson("/api/carpool/rides/{$a->id}/join", $this->joinBody($a))->assertCreated();
        $this->postJson("/api/carpool/rides/{$b->id}/join", $this->joinBody($b))->assertCreated();
        $this->assertNull($rider->fresh()->avatar_path);
    }

    public function test_a_rider_with_a_photo_is_never_asked(): void
    {
        $l = $this->listing();
        $rider = $this->rider('9990009011');
        Sanctum::actingAs($rider);
        $this->postJson("/api/carpool/rides/{$l->id}/join", $this->joinBody($l))->assertCreated();
        $this->assertFalse(CarpoolRider::query()->where('user_id', $rider->id)->exists());
    }

    // ---- 3. Chats: visible days and retention days ----

    public function test_past_the_visible_days_a_chat_stays_listed_but_its_messages_are_hidden_until_retention_deletes_it(): void
    {
        $this->settingsSet(['chat_retention_days' => 5, 'chat_visible_days' => 2]);
        $l = $this->listing();
        $rider = $this->rider('9990009020');
        Sanctum::actingAs($rider);
        $this->postJson("/api/carpool/rides/{$l->id}/join", $this->joinBody($l))->assertCreated();
        $chat = CarpoolConversation::query()->firstOrFail();
        $this->postJson("/api/carpool/chats/{$chat->id}/messages", ['body' => 'See you at Rajbagh'])->assertCreated();
        $l->status = CarpoolListing::STATUS_COMPLETED;
        $l->save();
        $this->artisan('carpool:prune-chats')->assertSuccessful();

        // Within the visible days: messages show.
        CarpoolConversation::query()->update(['ended_at' => now()->subDays(1)]);
        $t = $this->getJson("/api/carpool/chats/{$chat->id}")->assertOk()->assertJsonPath('messages_hidden', false)->assertJsonPath('visible_days', 2);
        $this->assertNotEmpty($t->json('messages'));
        $this->getJson('/api/carpool/chats')->assertJsonPath('visible_days', 2);

        // Past them: still listed under Past, but no messages and no last message.
        CarpoolConversation::query()->update(['ended_at' => now()->subDays(3)]);
        $this->getJson("/api/carpool/chats/{$chat->id}")->assertOk()->assertJsonPath('messages_hidden', true)
            ->assertJsonCount(0, 'messages')->assertJsonPath('writable', false);
        $box = $this->getJson('/api/carpool/chats')->json('past.0');
        $this->assertSame($l->id, $box['listing']['id']);
        $this->assertTrue($box['conversations'][0]['conversation']['messages_hidden']);
        $this->assertNull($box['conversations'][0]['last']);

        // Admin still has them until the retention days; the clean-up keeps them now and deletes them after.
        $this->artisan('carpool:prune-chats')->assertSuccessful();
        $this->assertSame(1, CarpoolConversation::query()->count());
        CarpoolConversation::query()->update(['ended_at' => now()->subDays(6)]);
        $this->artisan('carpool:prune-chats')->assertSuccessful();
        $this->assertSame(0, CarpoolConversation::query()->count());
    }

    // ---- Admin settings ----

    public function test_the_new_settings_start_from_config_and_the_admin_can_change_them(): void
    {
        $this->admin();
        $s = $this->getJson('/api/admin/carpool/settings')->assertOk();
        foreach (CarpoolSetting::EDITABLE as $key) {
            $this->assertSame((int) config("carpool.{$key}"), $s->json("data.{$key}"), $key);
            $this->assertSame((int) config("carpool.{$key}"), $s->json("data.limits.{$key}.default"), $key);
        }

        $this->patchSettings(['suggest_radius_m' => 4500, 'seats_max' => 4, 'delay_minutes' => 15, 'chat_visible_days' => 1])->assertOk()
            ->assertJsonPath('data.suggest_radius_m', 4500)->assertJsonPath('data.seats_max', 4)->assertJsonPath('data.delay_minutes', 15);
        $this->assertSame(4500, CarpoolSetting::number('suggest_radius_m'));
        // The apps get the admin's values.
        $this->getJson('/api/carpool/config')->assertJsonPath('seats_max', 4)->assertJsonPath('delay_minutes', 15)->assertJsonPath('chat_visible_days', 1);

        // Out of range is refused.
        $this->patchSettings(['suggest_max' => 0])->assertStatus(422)->assertJsonValidationErrors('suggest_max');
    }

    public function test_messages_cannot_stay_visible_longer_than_chats_are_kept(): void
    {
        $this->admin();
        $this->patchSettings(['chat_retention_days' => 3, 'chat_visible_days' => 3])->assertOk();
        $this->patchSettings(['chat_visible_days' => 4])->assertStatus(422)->assertJsonValidationErrors('chat_visible_days');
        $this->patchSettings(['chat_retention_days' => 2])->assertStatus(422)->assertJsonValidationErrors('chat_visible_days');
        $this->assertSame(3, CarpoolSetting::number('chat_visible_days'));
        $this->assertSame(3, (int) CarpoolSetting::current()->chat_retention_days);
    }

    public function test_a_moved_rule_follows_the_admin_setting(): void
    {
        $this->settingsSet(['seats_max' => 2]);
        $l = $this->listing();
        Sanctum::actingAs($this->rider('9990009030'));
        $this->getJson("/api/carpool/rides/{$l->id}?seats=3")->assertStatus(422)->assertJsonValidationErrors('seats');
        $this->getJson("/api/carpool/rides/{$l->id}?seats=2")->assertOk();
    }
}

<?php

namespace Tests\Feature\Carpool;

use App\Models\Carpool\CarpoolBannedWord;
use App\Models\Carpool\CarpoolConversation;
use App\Models\Carpool\CarpoolReport;
use App\Models\Carpool\CarpoolListing;
use App\Models\Carpool\CarpoolRequest;
use App\Models\Carpool\CarpoolSetting;
use App\Models\Carpool\CarpoolVehicle;
use App\Models\City;
use App\Models\Driver;
use App\Models\User;
use App\Services\Carpool\CarpoolClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Audit K-01 (F-12, F-24): every carpool route that takes an id refuses a person it does not belong to and changes nothing; the last seat is given once. */
class CarpoolWrongPersonTest extends TestCase
{
    use RefreshDatabase;

    private City $city;
    private User $driverUser;
    private Driver $driver;

    /** About a quarter and three quarters along the test route, each ~100 m off it. */
    private const FROM = ['from_lat' => 34.0859, 'from_lng' => 74.7875];
    private const TO = ['to_lat' => 34.1159, 'to_lng' => 74.8225];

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
        $fill = array_diff_key($over, array_flip(['status', 'seats_taken']));
        $l = new CarpoolListing(array_merge([
            'start_lat' => 34.07, 'start_lng' => 74.77, 'start_name' => 'Bemina Bypass', 'start_address' => 'Bemina, Srinagar',
            'end_lat' => 34.13, 'end_lng' => 74.84, 'end_name' => 'Kashmir University', 'end_address' => 'Hazratbal, Srinagar',
            'route_summary' => 'Via Rajbagh', 'route_polyline' => $line, 'distance_m' => 10500, 'duration_s' => 1440,
            'min_lat' => 34.07, 'max_lat' => 34.13, 'min_lng' => 74.77, 'max_lng' => 74.84,
            'departs_at' => CarpoolClock::now()->addDay()->setTime(8, 30)->utc(),
            'seats_total' => 4, 'price_per_seat' => 60, 'is_free' => false, 'accepting_requests' => true,
        ], $fill));
        $l->driver_id = $this->driver->id;
        $l->vehicle_id = $this->driver->carpoolVehicle->id;
        $l->city_id = $this->city->id;
        $l->status = $over['status'] ?? CarpoolListing::STATUS_PUBLISHED;
        $l->seats_taken = $over['seats_taken'] ?? 0;
        $l->save();

        return $l;
    }

    private function rider(string $phone, string $name = 'Bilal Khan', bool $photo = true): User
    {
        return User::factory()->create(['phone' => $phone, 'name' => $name, 'avatar_path' => $photo ? 'avatars/test.jpg' : null]);
    }

    private function tomorrow(): string
    {
        return CarpoolClock::now()->addDay()->toDateString();
    }

    private function searchUrl(array $over = []): string
    {
        return '/api/carpool/search?' . http_build_query(array_merge(self::FROM, self::TO, ['date' => $this->tomorrow(), 'seats' => 2], $over));
    }

    /** Asks to join with the suggested points from the carpool page. */
    private function join(User $rider, CarpoolListing $l, int $seats = 2): int
    {
        Sanctum::actingAs($rider);
        $page = $this->getJson("/api/carpool/rides/{$l->id}?" . http_build_query(self::FROM + self::TO + ['seats' => $seats]))->assertOk();
        $s = $page->json('data.suggested');

        return $this->postJson("/api/carpool/rides/{$l->id}/join", [
            'seats' => $seats,
            'pickup' => ['lat' => $s['pickup']['lat'], 'lng' => $s['pickup']['lng'], 'name' => 'Rajbagh'],
            'drop' => ['lat' => $s['drop']['lat'], 'lng' => $s['drop']['lng'], 'name' => 'Nigeen'],
        ])->assertCreated()->json('data.id');
    }

    private function asDriver(): void
    {
        Sanctum::actingAs($this->driverUser, ['act-as:driver']);
    }

    /** Rider asks, driver accepts. Returns [request id, direct conversation id]. */
    private function accepted(CarpoolListing $l, User $rider): array
    {
        $id = $this->join($rider, $l);
        $this->asDriver();
        $this->postJson("/api/carpool/driver/join-requests/{$id}/accept")->assertOk();
        $direct = CarpoolConversation::query()->where('request_id', $id)->firstOrFail()->id;

        return [$id, $direct];
    }

    /** A second approved carpool driver with a car, who owns nothing on the test carpool. */
    private function otherDriver(): User
    {
        $u = User::factory()->create(['phone' => '9990009901', 'name' => 'Other Driver']);
        $u->addRole('driver');
        $d = new \App\Models\Driver(['city_id' => $this->city->id, 'approval_status' => 'approved', 'vehicle_reg_no' => 'JK01ZZ0001']);
        $d->user_id = $u->id;
        $d->driver_type = 'carpool';
        $d->save();
        $car = new \App\Models\Carpool\CarpoolVehicle(['make' => 'Hyundai', 'model' => 'i20', 'colour' => 'Red', 'plate' => 'JK01ZZ0001', 'seats' => 4]);
        $car->driver_id = $d->id;
        $car->save();

        return $u;
    }

    /** @return array<string, mixed> everything a refused call must leave alone */
    private function snapshot(CarpoolListing $l, int $requestId): array
    {
        $l = $l->fresh();
        $r = CarpoolRequest::query()->find($requestId);

        return [
            'listing' => [$l->status, (string) $l->departs_at, $l->seats_taken, (bool) $l->accepting_requests, (string) $l->price_per_seat],
            'request' => [$r->status, (bool) $r->paid_marked, (string) $r->picked_up_at, (string) $r->dropped_at, (string) $r->no_show_at, $r->pickup_name],
            'messages' => \App\Models\Carpool\CarpoolMessage::query()->count(),
            'proposals' => \App\Models\Carpool\CarpoolPickupProposal::query()->orderBy('id')->get(['id', 'status'])->toArray(),
            'ratings' => \Illuminate\Support\Facades\DB::table('carpool_ratings')->count(),
        ];
    }

    public function test_a_stranger_driver_and_a_stranger_rider_are_refused_on_every_route(): void
    {
        $l = $this->listing();
        $rider = $this->rider('9990009801');
        [$id, $direct] = $this->accepted($l, $rider);
        $group = CarpoolConversation::query()->where('listing_id', $l->id)->where('kind', 'group')->firstOrFail()->id;
        Sanctum::actingAs($rider);
        $proposal = $this->postJson("/api/carpool/chats/{$direct}/pickup", ['lat' => 34.0759, 'lng' => 74.7770, 'name' => 'Nearer stop'])
            ->assertCreated()->json('data.proposal.id');
        $before = $this->snapshot($l, $id);

        $driverRoutes = [
            ['GET', "/api/carpool/driver/listings/{$l->id}"],
            ['PATCH', "/api/carpool/driver/listings/{$l->id}", ['price_per_seat' => 10]],
            ['POST', "/api/carpool/driver/listings/{$l->id}/delay"],
            ['POST', "/api/carpool/driver/listings/{$l->id}/cancel"],
            ['POST', "/api/carpool/driver/listings/{$l->id}/start"],
            ['POST', "/api/carpool/driver/listings/{$l->id}/complete"],
            ['POST', "/api/carpool/driver/listings/{$l->id}/position", ['lat' => 34.08, 'lng' => 74.78]],
            ['GET', "/api/carpool/driver/join-requests/{$id}"],
            ['POST', "/api/carpool/driver/join-requests/{$id}/accept"],
            ['POST', "/api/carpool/driver/join-requests/{$id}/decline"],
            ['POST', "/api/carpool/driver/join-requests/{$id}/remove"],
            ['POST', "/api/carpool/driver/join-requests/{$id}/paid", ['paid' => true]],
            ['POST', "/api/carpool/driver/join-requests/{$id}/check-code", ['code' => '0000']],
            ['POST', "/api/carpool/driver/join-requests/{$id}/pick-up", ['code' => '0000']],
            ['POST', "/api/carpool/driver/join-requests/{$id}/drop"],
            ['POST', "/api/carpool/driver/join-requests/{$id}/no-show"],
            ['GET', "/api/carpool/chats/{$direct}"],
            ['POST', "/api/carpool/chats/{$direct}/messages", ['body' => 'hello']],
            ['POST', "/api/carpool/chats/{$group}/messages", ['body' => 'hello']],
            ['POST', "/api/carpool/pickup-proposals/{$proposal}/accept"],
            ['POST', "/api/carpool/pickup-proposals/{$proposal}/decline"],
        ];
        $riderRoutes = [
            ['GET', "/api/carpool/rides/{$l->id}/position"],
            ['POST', "/api/carpool/join-requests/{$id}/withdraw"],
            ['POST', "/api/carpool/join-requests/{$id}/leave"],
            ['POST', "/api/carpool/rides/{$l->id}/rating", ['stars' => 1]],
            ['GET', "/api/carpool/chats/{$direct}"],
            ['GET', "/api/carpool/chats/{$group}"],
            ['POST', "/api/carpool/chats/{$direct}/messages", ['body' => 'hello']],
            ['POST', "/api/carpool/chats/{$group}/messages", ['body' => 'hello']],
            ['POST', "/api/carpool/chats/{$group}/read"],
            ['POST', "/api/carpool/chats/{$direct}/pickup", ['lat' => 34.0759, 'lng' => 74.7770, 'name' => 'X']],
            ['POST', "/api/carpool/pickup-proposals/{$proposal}/accept"],
            ['POST', "/api/carpool/pickup-proposals/{$proposal}/decline"],
            // A rider on the driver's routes gets nothing either.
            ['GET', "/api/carpool/driver/listings/{$l->id}"],
            ['POST', "/api/carpool/driver/join-requests/{$id}/accept"],
        ];

        $check = function (User $who, array $routes, string $label) {
            foreach ($routes as $r) {
                Sanctum::actingAs($who);
                $status = $this->json($r[0], $r[1], $r[2] ?? [])->getStatusCode();
                $this->assertContains($status, [403, 404, 422], "{$label}: {$r[0]} {$r[1]} answered {$status}");
            }
        };
        $check($this->otherDriver(), $driverRoutes, 'stranger driver');
        $check($this->rider('9990009802', 'Stranger Rider'), $riderRoutes, 'stranger rider');

        $this->assertEquals($before, $this->snapshot($l, $id), 'a refused call changed something');
    }

    public function test_the_last_seats_cannot_be_given_twice(): void
    {
        $l = $this->listing(['seats_total' => 2]);
        $a = $this->join($this->rider('9990009811', 'Asif Dar'), $l, 2);
        $b = $this->join($this->rider('9990009812', 'Basit Mir'), $l, 2);
        $this->asDriver();
        $this->postJson("/api/carpool/driver/join-requests/{$a}/accept")->assertOk();
        $this->postJson("/api/carpool/driver/join-requests/{$b}/accept")->assertStatus(422);
        $this->assertSame(2, $l->fresh()->seats_taken);
        $this->assertSame(1, CarpoolRequest::query()->where('listing_id', $l->id)->where('status', CarpoolRequest::STATUS_ACCEPTED)->count());
    }
}

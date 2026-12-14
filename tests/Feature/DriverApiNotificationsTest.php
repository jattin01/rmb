<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\Driver;
use App\Models\DriverNotification;
use App\Models\DriverTransitMixer;
use App\Models\DriverTripIssue;
use App\Models\LiveForecastNotification;
use App\Models\LiveOrderSchedule;
use App\Models\LiveOrderScheduleRejection;
use App\Models\RejectedQuantityReason;
use App\Models\TransitMixer;
use App\Models\TripReportReason;
use App\Models\User;
use App\Services\DriverApp\DriverNotifier;
use App\Services\Stages\TripStages;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * The driver app API (/api/driver/v1): the notification list, the trips the drivers are told about, the reasons, the problems and
 * rejected loads the drivers report (Dispatch is told), and the parts of the Cash app the Optimizer does not use.
 * Runs on the local copy of the database inside a transaction that is rolled back.
 *   php artisan test tests/Feature/DriverApiNotificationsTest.php
 */
class DriverApiNotificationsTest extends TestCase
{
    use DatabaseTransactions;

    private Driver $driver;
    private User $user;
    private TransitMixer $truck;
    /** @var LiveOrderSchedule[] 0: not started, 1: not started, 2: running in the travel stage */
    private array $trips = [];
    private array $auth;

    protected function setUp(): void
    {
        parent::setUp();
        $withTruck = DriverTransitMixer::where('status', 'Active')
            ->whereIn('transit_mixer_id', TransitMixer::where('status', 'Active')->pluck('id'))->pluck('driver_id');
        $this->driver = Driver::where('status', 'Active')->whereNotNull('user_id')->whereNotNull('phone')->whereIn('id', $withTruck)
            ->whereIn('user_id', User::where('status', 'Active')->pluck('id'))->first() ?? new Driver();
        $this->user = $this->driver->exists ? (User::find($this->driver->user_id) ?? new User()) : new User();
        $source = LiveOrderSchedule::where('status', 'Active')->whereHas('order')->latest('id')->limit(3)->get();
        if (! $this->driver->exists || ! $this->user->exists || $source->count() < 3) {
            $this->markTestSkipped('Needs an active driver with a login and a truck, and three live trips, in the local database copy.');
        }
        $this->truck = TransitMixer::find(DriverTransitMixer::where('driver_id', $this->driver->id)->where('status', 'Active')
            ->whereIn('transit_mixer_id', TransitMixer::where('status', 'Active')->pluck('id'))->value('transit_mixer_id'));

        $base = ScheduleClock::now()->startOfMinute()->addHours(2);
        foreach ($source as $i => $t) {
            $cols = ['driver_id' => $this->driver->id, 'transit_mixer_id' => $this->truck->id, 'schedule_date' => ScheduleClock::now()->toDateString(), 'driver_response' => null,
                'driver_responded_at' => null, 'driver_decline_reason' => null, 'trip' => $i + 1, 'cleaning_place' => 'site', 'batching_qty' => 8];
            $at = $base->copy()->addHours($i);
            foreach (TripStages::STAGES as $s) {
                $cols["planned_{$s}_start"] = $at->copy();
                $cols["planned_{$s}_end"] = $at->copy()->addMinutes(10);
                $cols["planned_{$s}_time"] = 10;
                $cols["actual_{$s}_start"] = $cols["actual_{$s}_end"] = $cols["actual_{$s}_time"] = null;
                $at->addMinutes(10);
            }
            if ($i === 2) {
                foreach (['loading', 'qc'] as $s) {
                    $cols["actual_{$s}_start"] = ScheduleClock::now()->subMinutes(40);
                    $cols["actual_{$s}_end"] = ScheduleClock::now()->subMinutes(30);
                }
                $cols['actual_travel_start'] = ScheduleClock::now()->subMinutes(30);
            }
            $t->forceFill($cols)->save();
            $this->trips[$i] = $t->fresh();
        }
        $this->driver->forceFill(['active_vehicle_type' => null, 'active_vehicle_id' => null])->save();
        $this->user->tokens()->delete();
        $this->auth = ['Authorization' => 'Bearer ' . $this->user->createToken('driver-app', ['driver-app'])->plainTextToken];
        DriverNotification::query()->delete();
        LiveForecastNotification::query()->delete();
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path("tests/fixtures/driver-api/{$name}.json")), true);
    }

    /** The same fields as the sample (objects recursively; a list is compared by its first row; null / empty are open). */
    private function assertSameShape(array $sample, array $actual, string $path = ''): void
    {
        foreach ($sample as $key => $value) {
            $this->assertArrayHasKey($key, $actual, "missing {$path}{$key}");
            if (is_array($value) && $value !== [] && is_array($actual[$key]) && $actual[$key] !== []) {
                if (array_is_list($value)) {
                    if (is_array($value[0])) {
                        $this->assertSameShape($value[0], $actual[$key][0], "{$path}{$key}.");
                    }
                } else {
                    $this->assertSameShape($value, $actual[$key], "{$path}{$key}.");
                }
            }
        }
    }

    private function reason(string $class, int $company, string $text)
    {
        $r = (new $class())->forceFill(['group_company_id' => $company, 'reason' => $text, 'status' => 'Active']);
        $r->save();

        return $r;
    }

    private function dispatchPeople(): int
    {
        return User::whereHas('role', fn ($q) => $q->whereIn('name', config('wialon.forecast.dispatch_roles')))
            ->whereHas('access_rights', fn ($q) => $q->where('group_company_id', $this->trips[0]->group_company_id))->count();
    }

    private function mine(string $category): int
    {
        return DriverNotification::where('driver_id', $this->driver->id)->where('category', $category)->count();
    }

    // ---------------------------------------------------------------- the list

    public function test_the_notification_list_is_read_one_by_one_or_all_and_only_the_own_ones(): void
    {
        foreach (['trip_assigned', 'trip_changed', 'trip_cancelled'] as $c) {
            DriverNotification::create(['driver_id' => $this->driver->id, 'category' => $c, 'title' => 'T ' . $c, 'body' => 'B', 'trip_type' => 'truck', 'trip_id' => $this->trips[0]->id]);
        }
        $other = DriverNotification::create(['driver_id' => $this->driver->id + 100000, 'category' => 'trip_assigned', 'title' => 'x', 'body' => 'y']);

        $list = $this->getJson('/api/driver/v1/notifications', $this->auth)->assertOk()->json();
        $this->assertSameShape($this->fixture('notifications'), $list);
        $this->assertSame(3, $list['unread']);
        $this->assertSame(3, $list['page']['total']);
        $this->assertFalse($list['notifications'][0]['isRead']);

        $this->postJson('/api/driver/v1/notifications/' . $list['notifications'][0]['id'] . '/read', [], $this->auth)->assertOk()->assertJson(['success' => true]);
        $this->assertSame(2, $this->getJson('/api/driver/v1/notifications?unread=1', $this->auth)->json('unread'));
        $this->assertCount(2, $this->getJson('/api/driver/v1/notifications?unread=1', $this->auth)->json('notifications'));

        $all = $this->postJson('/api/driver/v1/notifications/read-all', [], $this->auth)->assertOk()->json();
        $this->assertSameShape($this->fixture('notifications-read-all'), $all);
        $this->assertSame(2, $all['marked']);

        $this->postJson('/api/driver/v1/notifications/' . $other->id . '/read', [], $this->auth)->assertStatus(404);
        $this->assertNull($other->fresh()->read_at);
    }

    // ---------------------------------------------------------------- the trips the driver is told about

    public function test_the_driver_is_told_about_a_new_trip_once_about_a_change_and_about_a_trip_taken_away(): void
    {
        $notifier = app(DriverNotifier::class);

        $notifier->run();
        $this->assertSame(2, $this->mine('trip_assigned'), 'the two trips not started; the running one is not news');
        $first = DriverNotification::where('driver_id', $this->driver->id)->where('trip_id', $this->trips[0]->id)->first();
        $this->assertSame('truck', $first->trip_type);
        $this->assertStringContainsString($this->trips[0]->order_no, $first->body);
        $this->assertStringContainsString($this->truck->truck_name, $first->body);

        $notifier->run();
        $this->assertSame(2, $this->mine('trip_assigned'), 'the same trip is not told again');
        $this->assertSame(0, $this->mine('trip_changed'));

        // The time changes: the driver is told.
        $this->trips[0]->forceFill(['planned_loading_start' => \Carbon\Carbon::parse($this->trips[0]->planned_loading_start)->addMinutes(45)])->save();
        $notifier->run();
        $this->assertSame(1, $this->mine('trip_changed'));
        $notifier->run();
        $this->assertSame(1, $this->mine('trip_changed'), 'once per change');

        // The trip is taken away.
        $this->trips[1]->forceFill(['status' => 'Inactive'])->save();
        $notifier->run();
        $this->assertSame(1, $this->mine('trip_cancelled'));
        $notifier->run();
        $this->assertSame(1, $this->mine('trip_cancelled'));
    }

    public function test_a_trip_given_to_another_driver_is_cancelled_for_the_first_and_new_for_the_second(): void
    {
        $other = Driver::where('id', '!=', $this->driver->id)->where('status', 'Active')->first();
        if (! $other) {
            $this->markTestSkipped('Needs a second driver.');
        }
        $notifier = app(DriverNotifier::class);
        $notifier->run();

        $this->trips[0]->forceFill(['driver_id' => $other->id])->save();
        $notifier->run();

        $this->assertSame(1, DriverNotification::where('driver_id', $this->driver->id)->where('trip_id', $this->trips[0]->id)->where('category', 'trip_cancelled')->count());
        $this->assertSame(1, DriverNotification::where('driver_id', $other->id)->where('trip_id', $this->trips[0]->id)->where('category', 'trip_assigned')->count());
    }

    public function test_the_notify_command_runs(): void
    {
        $this->artisan('driver:notify')->assertExitCode(0);

        $this->assertSame(2, $this->mine('trip_assigned'));
    }

    // ---------------------------------------------------------------- reasons, problems, rejected loads

    public function test_the_reasons_are_those_of_the_company_of_the_driver(): void
    {
        $this->reason(RejectedQuantityReason::class, $this->driver->group_company_id, 'Slump too high');
        $this->reason(RejectedQuantityReason::class, $this->driver->group_company_id + 1000, 'Another company');
        $this->reason(TripReportReason::class, $this->driver->group_company_id, 'Road closed');

        $json = $this->getJson('/api/driver/v1/reasons', $this->auth)->assertOk()->json();

        $this->assertSameShape($this->fixture('reasons'), $json);
        $this->assertContains('Slump too high', array_column($json['rejectionReasons'], 'reason'));
        $this->assertNotContains('Another company', array_column($json['rejectionReasons'], 'reason'));
        $this->assertContains('Road closed', array_column($json['issueReasons'], 'reason'));
        $this->assertSame(['breakdown', 'delay', 'site_not_ready', 'accident', 'other'], array_column($json['issueTypes'], 'key'));
        $this->assertContains('Truck breakdown', $json['declineReasons']);
    }

    public function test_a_problem_is_saved_listed_and_tells_dispatch(): void
    {
        $this->postJson('/api/driver/v1/issues', ['type' => 'delay', 'tripId' => $this->trips[2]->id], $this->auth)->assertStatus(422)->assertJson(['code' => 'VALIDATION_ERROR']);
        $this->postJson('/api/driver/v1/issues', ['type' => 'other'], $this->auth)->assertStatus(422);
        $this->postJson('/api/driver/v1/issues', ['type' => 'nonsense'], $this->auth)->assertStatus(422);

        $json = $this->postJson('/api/driver/v1/issues', ['type' => 'delay', 'tripId' => $this->trips[2]->id, 'delayMinutes' => 15, 'remarks' => 'Traffic on the road'], $this->auth)
            ->assertStatus(201)->json();

        $this->assertSameShape($this->fixture('issue'), $json);
        $this->assertSame('open', $json['issue']['status']);
        $this->assertSame(15, $json['issue']['delayMinutes']);
        $this->assertSame($this->trips[2]->id, $json['issue']['tripId']);
        $told = LiveForecastNotification::where('type', 'issue')->where('order_id', $this->trips[2]->order_id)->get();
        $this->assertSame($this->dispatchPeople(), $told->count());
        if ($told->isNotEmpty()) {
            $this->assertStringContainsString('15 min late', $told->first()->body);
        }

        // Without a trip it is saved too (nobody is told: there is no order).
        $this->postJson('/api/driver/v1/issues', ['type' => 'breakdown', 'remarks' => 'Flat tyre'], $this->auth)->assertStatus(201);

        $list = $this->getJson('/api/driver/v1/issues', $this->auth)->assertOk()->json();
        $this->assertSameShape($this->fixture('issues'), $list);
        $this->assertCount(2, $list['issues']);
        DriverTripIssue::where('driver_id', $this->driver->id)->where('type', 'delay')->update(['status' => 'resolved', 'resolved_at' => now()]);
        $this->assertCount(1, $this->getJson('/api/driver/v1/issues?status=open', $this->auth)->json('issues'));
        $this->assertCount(1, $this->getJson('/api/driver/v1/issues?status=resolved', $this->auth)->json('issues'));

        $this->postJson('/api/driver/v1/issues', ['type' => 'delay', 'delayMinutes' => 5, 'tripId' => 99999999], $this->auth)->assertStatus(404)->assertJson(['code' => 'TRIP_NOT_FOUND']);
    }

    public function test_a_rejected_load_is_saved_with_the_stage_it_was_found_in_and_tells_dispatch(): void
    {
        $reason = $this->reason(RejectedQuantityReason::class, $this->driver->group_company_id, 'Slump too high');
        $url = '/api/driver/v1/trips/' . $this->trips[2]->id . '/rejection';

        $this->postJson($url, ['reasonId' => $reason->id, 'quantity' => 99], $this->auth)->assertStatus(422)->assertJson(['code' => 'VALIDATION_ERROR']);
        $this->postJson('/api/driver/v1/trips/' . $this->trips[0]->id . '/rejection', ['reasonId' => $reason->id, 'quantity' => 1], $this->auth)
            ->assertStatus(409)->assertJson(['code' => 'REJECTION_NOT_ALLOWED']);

        $json = $this->postJson($url, ['reasonId' => $reason->id, 'quantity' => 0.5, 'remarks' => 'Too wet'], $this->auth)->assertStatus(201)->json();

        $this->assertSameShape($this->fixture('rejection'), $json);
        $row = LiveOrderScheduleRejection::where('trip_id', $this->trips[2]->id)->first();
        $this->assertSame('On Site Travel', $row->activity);
        $this->assertEquals(0.5, (float) $row->quantity);
        $this->assertSame($reason->id, (int) $row->reject_reason_id);
        $this->assertSame($this->dispatchPeople(), LiveForecastNotification::where('type', 'rejection')->where('order_id', $this->trips[2]->order_id)->count());
    }

    // ---------------------------------------------------------------- not used by the Optimizer

    public function test_the_parts_of_the_cash_app_the_optimizer_does_not_use_answer_so_that_no_screen_breaks(): void
    {
        $this->assertArrayHasKey('driver', $this->postJson('/api/driver/v1/me/availability', ['available' => false], $this->auth)->assertOk()->json());
        $this->assertSameShape($this->fixture('cash-empty'), $this->getJson('/api/driver/v1/cash', $this->auth)->assertOk()->json());
        $this->assertSameShape($this->fixture('payment-prepaid'), $this->getJson('/api/driver/v1/trips/' . $this->trips[0]->id . '/payment', $this->auth)->assertOk()->json());
        $this->assertSame([], $this->getJson('/api/driver/v1/messages', $this->auth)->assertOk()->json('items'));
        $this->assertSame([], $this->getJson('/api/driver/v1/support/tickets', $this->auth)->assertOk()->json('items'));
        $this->assertSame([], $this->getJson('/api/driver/v1/support/categories', $this->auth)->assertOk()->json('categories'));
        $this->assertSame([], $this->getJson('/api/driver/v1/trips/' . $this->trips[0]->id . '/handover', $this->auth)->assertOk()->json('options'));

        foreach ([
            ['POST', '/api/driver/v1/trips/' . $this->trips[2]->id . '/pod'],
            ['POST', '/api/driver/v1/trips/' . $this->trips[2]->id . '/payment'],
            ['POST', '/api/driver/v1/trips/' . $this->trips[0]->id . '/handover'],
            ['POST', '/api/driver/v1/messages'],
            ['POST', '/api/driver/v1/support/tickets'],
            ['POST', '/api/driver/v1/firebase/token'],
        ] as [$method, $url]) {
            $this->json($method, $url, [], $this->auth)->assertStatus(409)->assertJson(['code' => 'NOT_AVAILABLE']);
        }
        $this->getJson('/api/driver/v1/trips/' . $this->trips[0]->id . '/delivery-note', $this->auth)->assertStatus(404)->assertJson(['code' => 'NOT_AVAILABLE']);
        $this->getJson('/api/driver/v1/delivery-notes/DN-1')->assertStatus(404);
    }
}

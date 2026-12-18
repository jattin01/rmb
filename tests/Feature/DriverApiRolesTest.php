<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\Driver;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripQcReading;
use App\Models\Pump;
use App\Models\User;
use App\Services\Stages\TripStages;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * The extra logins of the driver app: the QC technician (plant QC and site inspection, with slump, temperature, cubes and
 * remarks). The pump operator (the DCO of RMB) keeps every stage of his pump jobs. A stage another login records has no button.
 * Runs on the local copy of the database inside a transaction that is rolled back.
 *   php artisan test tests/Feature/DriverApiRolesTest.php
 */
class DriverApiRolesTest extends TestCase
{
    use DatabaseTransactions;

    private Driver $tech;
    private Driver $dco;
    private LiveOrderSchedule $trip;
    private LiveOrderPumpSchedule $job;
    private Pump $pump;
    private array $techAuth;
    private array $pumpAuth;

    protected function setUp(): void
    {
        parent::setUp();
        $drivers = Driver::where('status', 'Active')->whereNotNull('user_id')->whereNotNull('phone')
            ->whereIn('user_id', User::where('status', 'Active')->pluck('id'))->limit(2)->get();
        $trip = LiveOrderSchedule::where('status', 'Active')->whereHas('order')->latest('id')->first();
        $job = LiveOrderPumpSchedule::where('status', 'Active')->whereHas('order')->latest('id')->first();
        $pump = $job ? Pump::withoutGlobalScopes()->whereNull('deleted_at')->where('status', 'Active')->first() : null;
        if ($drivers->count() < 2 || ! $trip || ! $job || ! $pump) {
            $this->markTestSkipped('Needs two active drivers with a login, a live truck trip, a live pump job and a pump in the local database copy.');
        }
        [$this->tech, $this->dco] = [$drivers[0], $drivers[1]];
        $this->tech->forceFill(['user_role' => 'qc_technician', 'group_company_id' => $trip->group_company_id, 'active_vehicle_type' => null, 'active_vehicle_id' => null])->save();
        $this->dco->forceFill(['user_role' => 'operator', 'group_company_id' => $job->group_company_id, 'active_vehicle_type' => null, 'active_vehicle_id' => null])->save();

        // The truck trip is at its site inspection (loading, QC and travel done).
        $at = ScheduleClock::now()->startOfMinute()->subHours(1);
        $cols = ['driver_response' => 'accepted', 'schedule_date' => ScheduleClock::now()->toDateString(), 'cleaning_place' => 'site'];
        foreach (TripStages::STAGES as $s) {
            $cols["actual_{$s}_start"] = $cols["actual_{$s}_end"] = $cols["actual_{$s}_time"] = null;
        }
        foreach (['loading', 'qc', 'travel'] as $s) {
            $cols["actual_{$s}_start"] = $at->copy();
            $cols["actual_{$s}_end"] = $at->copy()->addMinutes(5);
            $cols["actual_{$s}_time"] = 5;
            $at->addMinutes(5);
        }
        $cols['actual_insp_start'] = $at->copy();
        $trip->forceFill($cols)->save();
        $this->trip = $trip->fresh();
        LiveOrderPumpSchedule::where('order_id', $trip->order_id)->update(['actual_install_end' => ScheduleClock::now()->subMinutes(10)]);

        // The pump job: plant QC done, on the way to the site. Its operator is the DCO of RMB (role operator).
        $pump->forceFill(['operator_id' => $this->dco->id])->save();
        $this->pump = $pump;
        $jobCols = ['pump_id' => $pump->id, 'driver_response' => 'accepted', 'schedule_date' => ScheduleClock::now()->toDateString()];
        foreach (TripStages::PUMP_STAGES as $s) {
            $jobCols["actual_{$s}_start"] = $jobCols["actual_{$s}_end"] = $jobCols["actual_{$s}_time"] = null;
        }
        $at = ScheduleClock::now()->startOfMinute()->subMinutes(40);
        $jobCols['actual_qc_start'] = $at->copy();
        $jobCols['actual_qc_end'] = $at->copy()->addMinutes(5);
        $jobCols['actual_qc_time'] = 5;
        $jobCols['actual_travel_start'] = $at->copy()->addMinutes(6);
        $job->forceFill($jobCols)->save();
        $this->job = $job->fresh();

        // Dispatch gave both orders to the technician: he sees only the orders assigned to him.
        \App\Models\LiveOrder::whereIn('id', [$trip->order_id, $job->order_id])->update(['qc_technician_id' => $this->tech->id]);

        $this->techAuth = $this->auth($this->tech);
        $this->pumpAuth = $this->auth($this->dco);
    }

    private function auth(Driver $driver): array
    {
        $user = User::find($driver->user_id);
        $user->tokens()->delete();

        return ['Authorization' => 'Bearer ' . $user->createToken('driver-app', ['driver-app'])->plainTextToken];
    }

    private function qcUrl(string $type, int $id, string $action = ''): string
    {
        return '/api/driver/v1/qc/trips/' . $type . '/' . $id . ($action ? '/' . $action : '');
    }

    public function test_the_technician_sees_the_trips_that_wait_for_him_with_everything_about_them(): void
    {
        $list = $this->getJson('/api/driver/v1/qc/trips?filter=needs_me', $this->techAuth)->assertOk()->json();
        $row = collect($list['trips'])->first(fn ($t) => $t['type'] === 'truck' && $t['id'] === $this->trip->id);
        $this->assertNotNull($row, 'the trip at its site inspection is on his list');
        $this->assertTrue($row['needsMe']);

        $detail = $this->getJson($this->qcUrl('truck', $this->trip->id), $this->techAuth)->assertOk()->json('trip');
        $this->assertTrue($detail['qc']['canAct']);
        $this->assertSame(['slumpMm', 'temperatureC'], $detail['qc']['requiredReadings']);
        $this->assertSame($this->trip->order_no, $detail['orderNo']);
        $this->assertTrue($detail['siteRevealed'], 'the site, mix and customer are shown to him from the start');
        $this->assertSame('finish_stage', $detail['nextAction']['kind']);
        $this->assertSame('insp', $detail['nextAction']['stage']);
        $this->assertArrayHasKey('dnNumber', $detail['qc']);
        $this->assertArrayHasKey('truckNo', $detail['qc']);
    }

    public function test_the_site_inspection_needs_slump_and_temperature_and_keeps_the_readings(): void
    {
        $url = $this->qcUrl('truck', $this->trip->id, 'stage');

        $r = $this->postJson($url, ['stage' => 'insp'], $this->techAuth)->assertStatus(422)->json();
        $this->assertSame('VALIDATION_ERROR', $r['code']);
        $this->assertArrayHasKey('slumpMm', $r['fields']);
        $this->assertArrayHasKey('temperatureC', $r['fields']);
        $this->assertNull($this->trip->fresh()->actual_insp_end, 'a refused tap leaves the trip as it was');

        $this->postJson($url, ['stage' => 'insp', 'slumpMm' => 900, 'temperatureC' => 28], $this->techAuth)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR');

        $ok = $this->postJson($url, ['stage' => 'insp', 'slumpMm' => 95, 'temperatureC' => 28.5, 'cubes' => 6, 'remarks' => 'Site ready'], $this->techAuth)->assertOk()->json();
        $this->assertFalse($ok['alreadyDone']);
        $this->assertNotNull($this->trip->fresh()->actual_insp_end);
        $this->assertSame('pouring', \App\Services\Stages\TripStages::current($this->trip->fresh()));
        $insp = collect($ok['trip']['stages'])->firstWhere('key', 'insp');
        $this->assertEquals(95, $insp['readings']['slumpMm']);
        $this->assertEquals(28.5, $insp['readings']['temperatureC']);
        $this->assertSame(6, $insp['readings']['cubes']);

        // The same tap again (a retry) does not add a second reading.
        $this->postJson($url, ['stage' => 'insp', 'slumpMm' => 95, 'temperatureC' => 28.5], $this->techAuth)->assertOk()->assertJsonPath('alreadyDone', true);
        $this->assertSame(1, LiveTripQcReading::where('trip_type', 'truck')->where('trip_id', $this->trip->id)->count());
    }

    public function test_the_technician_cannot_record_a_stage_that_is_not_his(): void
    {
        $r = $this->postJson($this->qcUrl('truck', $this->trip->id, 'stage'), ['stage' => 'pouring'], $this->techAuth)->assertStatus(403)->json();
        $this->assertSame('STAGE_NOT_YOURS', $r['code']);
    }

    public function test_a_driver_who_is_not_a_technician_cannot_use_the_qc_endpoints(): void
    {
        $this->tech->forceFill(['user_role' => 'driver'])->save();
        $this->getJson('/api/driver/v1/qc/trips', $this->techAuth)->assertStatus(403)->assertJsonPath('code', 'NOT_QC_TECHNICIAN');
    }

    public function test_the_profile_says_what_the_login_may_record(): void
    {
        $me = $this->getJson('/api/driver/v1/me', $this->pumpAuth)->assertOk()->json();
        $profile = $me['driver'] ?? $me;
        $this->assertSame('operator', $profile['role']);
        $this->assertNull($profile['stages'], 'the operator records every stage');

        $this->app['auth']->forgetGuards();   // one test, two sign-ins: the guard keeps the first user
        $techMe = $this->getJson('/api/driver/v1/me', $this->techAuth)->assertOk()->json();
        $techProfile = $techMe['driver'] ?? $techMe;
        $this->assertSame(['qc', 'insp'], $techProfile['stages']);
    }

    public function test_the_operator_keeps_every_stage_of_his_pump_job(): void
    {
        $url = '/api/driver/v1/trips/' . $this->job->id;

        $this->postJson($url . '/stage', ['stage' => 'travel'], $this->pumpAuth)->assertOk();
        // The inspection is not taken away from him: no "waiting for", he finishes it himself.
        $insp = $this->getJson($url, $this->pumpAuth)->assertOk()->json('trip');
        $this->assertSame('finish_stage', $insp['nextAction']['kind']);
        $this->assertSame('insp', $insp['nextAction']['stage']);
        $this->assertNull($insp['nextAction']['waitingFor']);

        $this->postJson($url . '/stage', ['stage' => 'insp'], $this->pumpAuth)->assertOk();
        $this->postJson($url . '/stage', ['stage' => 'install'], $this->pumpAuth)->assertOk();
        $this->assertSame('pouring', $this->getJson($url, $this->pumpAuth)->assertOk()->json('trip.nextAction.stage'));
    }

    public function test_the_technician_is_told_once_when_a_trip_reaches_his_stage(): void
    {
        $notifier = app(\App\Services\DriverApp\DriverNotifier::class);
        $count = fn () => \App\Models\DriverNotification::where('driver_id', $this->tech->id)->where('category', 'qc_needed')
            ->where('trip_type', 'truck')->where('trip_id', $this->trip->id)->count();

        $notifier->run();
        $this->assertSame(1, $count(), 'told when the trip is at the site inspection');
        $notifier->run();
        $this->assertSame(1, $count(), 'not told again');

        $note = \App\Models\DriverNotification::where('driver_id', $this->tech->id)->where('category', 'qc_needed')->where('trip_id', $this->trip->id)->first();
        $this->assertSame('Site inspection needed', $note->title);
        $this->assertStringContainsString($this->trip->order_no, $note->body);
    }

    public function test_dispatch_sees_the_readings_on_the_stages_of_the_order(): void
    {
        $this->postJson($this->qcUrl('truck', $this->trip->id, 'stage'), ['stage' => 'insp', 'slumpMm' => 110, 'temperatureC' => 31, 'cubes' => 4, 'remarks' => 'ok'], $this->techAuth)->assertOk();

        $order = \App\Models\LiveOrder::find($this->trip->order_id);
        $jobs = app(\App\Services\Stages\OrderStages::class)->forOrder($order)['jobs'];
        $job = collect($jobs)->first(fn ($j) => $j['type'] === 'truck' && $j['id'] === $this->trip->id);
        $insp = collect($job['stages'])->firstWhere('key', 'insp');

        $this->assertEquals(110, $insp['readings']['slumpMm']);
        $this->assertEquals(31, $insp['readings']['temperatureC']);
        $this->assertSame(4, $insp['readings']['cubes']);
        $this->assertNull(collect($job['stages'])->firstWhere('key', 'qc')['readings'], 'a stage with no reading says so');
    }

    public function test_the_technician_sees_only_the_orders_assigned_to_him(): void
    {
        \App\Models\LiveOrder::whereKey($this->trip->order_id)->update(['qc_technician_id' => null]);

        $list = $this->getJson('/api/driver/v1/qc/trips?filter=today', $this->techAuth)->assertOk()->json('trips');
        $this->assertNull(collect($list)->first(fn ($t) => $t['type'] === 'truck' && $t['id'] === $this->trip->id), 'an order nobody gave him is not on his list');
        $this->getJson($this->qcUrl('truck', $this->trip->id), $this->techAuth)->assertStatus(404)->assertJsonPath('code', 'TRIP_NOT_FOUND');
        $this->postJson($this->qcUrl('truck', $this->trip->id, 'stage'), ['stage' => 'insp', 'slumpMm' => 90, 'temperatureC' => 25], $this->techAuth)->assertStatus(404);

        // With assignment switched off every order of the company is his.
        config(['driver_app.qc.only_assigned' => false]);
        $this->app['auth']->forgetGuards();
        $list = $this->getJson('/api/driver/v1/qc/trips?filter=today', $this->techAuth)->assertOk()->json('trips');
        $this->assertNotNull(collect($list)->first(fn ($t) => $t['type'] === 'truck' && $t['id'] === $this->trip->id));
    }

    public function test_assigning_an_order_tells_the_technician_and_refuses_anyone_else(): void
    {
        $order = \App\Models\LiveOrder::find($this->trip->order_id);
        $order->forceFill(['qc_technician_id' => null])->save();
        $service = app(\App\Services\DriverApp\QcAssignment::class);
        $notes = fn () => \App\Models\DriverNotification::where('driver_id', $this->tech->id)->where('category', 'qc_assigned')->where('trip_id', $order->id);

        $this->assertNull($service->assign($order, $this->tech->id));
        $this->assertSame($this->tech->id, (int) $order->fresh()->qc_technician_id);
        $this->assertSame(1, $notes()->count());
        $this->assertSame('New order assigned', $notes()->first()->title);

        $this->assertNull($service->assign($order->fresh(), $this->tech->id), 'the same technician again changes nothing');
        $this->assertSame(1, $notes()->count());

        // A driver who is not a technician cannot be chosen.
        $this->assertNotNull($service->assign($order->fresh(), $this->dco->id));
        $this->assertSame($this->tech->id, (int) $order->fresh()->qc_technician_id);

        // Taking the order off him tells him too.
        $this->assertNull($service->assign($order->fresh(), null));
        $this->assertNull($order->fresh()->qc_technician_id);
        $this->assertSame('Order taken off you', $notes()->latest('id')->first()->title);
    }

    public function test_the_technician_of_a_finished_order_cannot_be_changed(): void
    {
        $order = \App\Models\LiveOrder::find($this->trip->order_id);
        $order->forceFill(['qc_technician_id' => $this->tech->id])->save();
        $service = app(\App\Services\DriverApp\QcAssignment::class);
        $notes = fn () => \App\Models\DriverNotification::where('category', 'qc_assigned')->where('trip_id', $order->id);
        $before = $notes()->count();
        $this->assertFalse(\App\Services\DriverApp\QcAssignment::finished($order), 'the truck trip of this order is at its site inspection');
        $this->assertFalse(app(\App\Services\Stages\OrderStages::class)->forOrder($order)['qc']['locked']);

        // Every truck trip of the order is complete.
        $at = \App\Helpers\ScheduleClock::now()->subHours(2);
        $cols = [];
        foreach (\App\Services\Stages\TripStages::STAGES as $stage) {
            $cols["actual_{$stage}_start"] = $at->copy();
            $cols["actual_{$stage}_end"] = $at->copy()->addMinutes(4);
            $cols["actual_{$stage}_time"] = 4;
            $at->addMinutes(5);
        }
        $this->trip->forceFill($cols)->save();
        // The other trips of the copy are out of the way.
        \App\Models\LiveOrderSchedule::where('order_id', $order->id)->where('id', '!=', $this->trip->id)->update(['status' => 'Inactive']);

        $this->assertTrue(\App\Services\DriverApp\QcAssignment::finished($order));
        $this->assertTrue(app(\App\Services\Stages\OrderStages::class)->forOrder($order)['qc']['locked']);
        $this->assertSame('The order is finished: its QC technician can no longer be changed.', $service->assign($order, null));
        $this->assertSame('The order is finished: its QC technician can no longer be changed.', $service->assign($order, $this->tech->id));
        $this->assertSame($this->tech->id, (int) $order->fresh()->qc_technician_id, 'nothing changed');
        $this->assertSame($before, $notes()->count(), 'nobody is told about an order that is finished');
    }

    public function test_who_may_assign_a_technician_is_a_setting(): void
    {
        $manager = new \App\Models\User();
        $manager->setRelation('role', (new \App\Models\Role())->forceFill(['name' => 'Manager']));
        $customer = new \App\Models\User();
        $customer->setRelation('role', (new \App\Models\Role())->forceFill(['name' => 'Customer']));

        $this->assertTrue(\App\Services\DriverApp\QcAssignment::canAssign($manager));
        $this->assertFalse(\App\Services\DriverApp\QcAssignment::canAssign($customer));

        config(['driver_app.qc.assign_roles' => ['Customer']]);
        $this->assertTrue(\App\Services\DriverApp\QcAssignment::canAssign($customer));
        $this->assertFalse(\App\Services\DriverApp\QcAssignment::canAssign($manager));
    }

    public function test_the_order_stages_say_who_the_technician_is_and_who_can_be_chosen(): void
    {
        $order = \App\Models\LiveOrder::find($this->trip->order_id);
        $qc = app(\App\Services\Stages\OrderStages::class)->forOrder($order)['qc'];

        $this->assertSame($this->tech->id, $qc['technicianId']);
        $this->assertSame(trim($this->tech->name), $qc['technicianName']);
        $this->assertContains($this->tech->id, array_column($qc['technicians'], 'id'));
        $this->assertNotContains($this->dco->id, array_column($qc['technicians'], 'id'), 'only QC technicians can be chosen');
    }

    public function test_a_truck_driver_waits_for_the_technician_of_his_order_and_not_otherwise(): void
    {
        // The second driver drives the truck trip (the trip is at its site inspection).
        $this->dco->forceFill(['user_role' => 'driver'])->save();
        $mixer = \App\Models\TransitMixer::where('status', 'Active')->first();
        $this->trip->forceFill(['driver_id' => $this->dco->id, 'transit_mixer_id' => $mixer->id])->save();
        $url = '/api/driver/v1/trips/' . $this->trip->id;

        // The order has a technician: the inspection is his, the driver has no button.
        $trip = $this->getJson($url, $this->pumpAuth)->assertOk()->json('trip');
        $this->assertSame('none', $trip['nextAction']['kind']);
        $this->assertSame('qc_technician', $trip['nextAction']['waitingFor']);
        $this->assertFalse(collect($trip['stages'])->firstWhere('key', 'insp')['ownedByMe']);
        $this->assertTrue(collect($trip['stages'])->firstWhere('key', 'pouring')['ownedByMe'], 'the other stages stay his');
        $this->postJson($url . '/stage', ['stage' => 'insp'], $this->pumpAuth)->assertStatus(403)->assertJsonPath('code', 'STAGE_NOT_YOURS');

        // The technician closes it, and the driver goes on.
        $this->app['auth']->forgetGuards();
        $this->postJson($this->qcUrl('truck', $this->trip->id, 'stage'), ['stage' => 'insp', 'slumpMm' => 100, 'temperatureC' => 27], $this->techAuth)->assertOk();
        $this->app['auth']->forgetGuards();
        $after = $this->getJson($url, $this->pumpAuth)->assertOk()->json('trip');
        $this->assertSame('finish_stage', $after['nextAction']['kind']);
        $this->assertSame('pouring', $after['nextAction']['stage']);

        // An order with no technician: the driver closes every stage as before.
        \App\Models\LiveOrderSchedule::whereKey($this->trip->id)->update(['actual_insp_end' => null, 'actual_insp_time' => null, 'actual_pouring_start' => null]);
        \App\Models\LiveOrder::whereKey($this->trip->order_id)->update(['qc_technician_id' => null]);
        $this->app['auth']->forgetGuards();
        $free = $this->getJson($url, $this->pumpAuth)->assertOk()->json('trip');
        $this->assertSame('finish_stage', $free['nextAction']['kind']);
        $this->assertSame('insp', $free['nextAction']['stage']);
    }
}

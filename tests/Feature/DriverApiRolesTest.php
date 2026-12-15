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
}

<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\CompanyLocation;
use App\Models\CustomerProjectSite;
use App\Models\LiveOrder;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripStageEvent;
use App\Models\LiveVehiclePosition;
use App\Models\TransitMixer;
use App\Models\WialonSetting;
use App\Services\Stages\StageDetector;
use App\Services\Stages\TripStages;
use App\Services\Wialon\VehicleSync;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Stages that change from the GPS position: plant exit, site arrival, site exit, back at the plant.
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/AutoStagesTest.php
 */
class AutoStagesTest extends TestCase
{
    use DatabaseTransactions;

    // Plant and site 14 km apart; "100 m" is about 0.0009 degrees of latitude.
    private const PLANT = [25.2000, 55.3000];
    private const SITE = [25.3200, 55.3000];

    private LiveOrderSchedule $trip;
    private TransitMixer $mixer;
    private WialonSetting $settings;
    private StageDetector $detector;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wialon.auto_stages_enabled' => true]);
        $order = LiveOrder::where('group_company_id', 1)->whereHas('schedule', fn ($q) => $q->where('status', 'Active'), '>=', 2)->first();
        $groups = TransitMixer::withoutGlobalScopes()->where('group_company_id', 1)->whereNull('deleted_at')->get()->groupBy(fn ($m) => VehicleSync::nameKey($m->truck_name));
        $mixer = $groups->filter(fn ($g, $k) => $k !== '' && $g->count() === 1 && preg_match('/^TM-\d+$/', $k))->map->first()->first();
        if (! $order || ! $mixer || ! $order->company_location_id || ! $order->site_id) {
            $this->markTestSkipped('Needs a live order of company 1 with a plant location and a project site, and a mixer named TM-<number>.');
        }
        $this->mixer = $mixer;
        WialonSetting::query()->delete();
        LiveVehiclePosition::query()->delete();
        $this->settings = WialonSetting::create(['group_company_id' => 1, 'token' => 't', 'enabled' => true, 'auto_stages' => true]);

        CompanyLocation::withoutGlobalScopes()->where('id', $order->company_location_id)->update(['latitude' => self::PLANT[0], 'longitude' => self::PLANT[1], 'radius_m' => null]);
        CustomerProjectSite::withoutGlobalScopes()->where('id', $order->site_id)->update(['latitude' => self::SITE[0], 'longitude' => self::SITE[1], 'radius_m' => null]);

        // The trip: loading has started, nothing else.
        $this->trip = LiveOrderSchedule::where('order_id', $order->id)->where('status', 'Active')->orderBy('trip')->first();
        $clear = [];
        foreach (TripStages::STAGES as $s) {
            $clear += ["actual_{$s}_start" => null, "actual_{$s}_end" => null, "actual_{$s}_time" => null];
        }
        $this->trip->forceFill(array_merge($clear, ['transit_mixer' => $mixer->truck_name, 'transit_mixer_id' => null, 'actual_loading_start' => ScheduleClock::now()->subHours(2)]))->save();
        $this->trip = $this->trip->fresh();
        $this->detector = app(StageDetector::class);
    }

    /** A position of the mixer $minutesAgo minutes ago, $metres metres north of $place. */
    private function at(array $place, float $metres, int $minutesAgo): void
    {
        LiveVehiclePosition::create(['group_company_id' => 1, 'vehicle_type' => 'mixer', 'vehicle_id' => $this->mixer->id, 'wialon_id' => 1,
            'latitude' => $place[0] + $metres / 111320, 'longitude' => $place[1], 'speed_kmh' => 0, 'recorded_at' => ScheduleClock::now()->subMinutes($minutesAgo), 'received_at' => now()]);
    }

    private function check(): array
    {
        $closed = $this->detector->check($this->trip, $this->mixer, $this->settings);
        $this->trip = $this->trip->fresh();

        return $closed;
    }

    public function test_a_truck_goes_through_the_trip_by_itself(): void
    {
        // Loading at the plant (positions get newer down this test, like a real trip).
        $this->at(self::PLANT, 20, 90);
        $this->at(self::PLANT, 30, 85);
        $this->assertSame([], $this->check(), 'still at the plant');
        // Out of the plant: loading and Plant QC end, On the way starts.
        $this->at(self::PLANT, 900, 80);
        $this->at(self::PLANT, 1500, 79);
        $this->assertSame(['loading', 'qc'], $this->check());
        $this->assertSame('travel', TripStages::current($this->trip));
        $this->assertNotNull($this->trip->actual_qc_end);
        // A truck that left while still loading ends loading and Plant QC at the moment it left: no minute in between.
        $this->assertEquals($this->trip->actual_loading_end, $this->trip->actual_qc_start);
        $this->assertEquals($this->trip->actual_loading_end, $this->trip->actual_qc_end);
        // The admin popup shows where the stage came from.
        $row = collect(app(\App\Services\Wialon\OrderTracking::class)->forOrder($this->trip->order)['trucks'])->firstWhere('tripId', $this->trip->id);
        $this->assertSame('On Site Travel', $row['stage']);
        $this->assertSame('gps', $row['stageSource']);

        // On the way: not at the site yet, then inside it twice: Site QC starts.
        $this->at(self::SITE, 5000, 60);
        $this->at(self::SITE, 3000, 55);
        $this->assertSame([], $this->check());
        $this->at(self::SITE, 80, 50);
        $this->assertSame([], $this->check(), 'one position inside is not enough');
        $this->at(self::SITE, 60, 49);
        $this->assertSame(['travel'], $this->check());
        $this->assertSame('insp', TripStages::current($this->trip));

        // Inspection and pouring are never closed by GPS; Dispatch does them.
        $this->assertSame([], $this->check());
        $stages = app(TripStages::class);
        $this->assertTrue($stages->finish($this->trip, 'insp', ScheduleClock::now(), LiveTripStageEvent::ADMIN));
        $this->trip = $this->trip->fresh();
        $this->assertTrue($stages->finish($this->trip, 'pouring', ScheduleClock::now(), LiveTripStageEvent::ADMIN));
        $this->trip = $this->trip->fresh();
        $this->assertSame('cleaning', TripStages::current($this->trip));

        // Cleaning on site, then away from the site: Return starts.
        $this->at(self::SITE, 100, 30);
        $this->assertSame([], $this->check(), 'still at the site');
        $this->at(self::SITE, 2000, 20);
        $this->at(self::SITE, 2500, 19);
        $this->assertSame(['cleaning'], $this->check());
        $this->assertSame('return', TripStages::current($this->trip));

        // Back inside the plant: the trip is finished.
        $this->at(self::PLANT, 150, 10);
        $this->at(self::PLANT, 100, 9);
        $this->assertSame(['return'], $this->check());
        $this->assertNull(TripStages::current($this->trip));
        $this->assertNotNull($this->trip->actual_return_end);

        $gps = LiveTripStageEvent::where('trip_id', $this->trip->id)->where('source', 'gps')->where('kind', 'end')->pluck('stage')->all();
        $this->assertSame(['loading', 'qc', 'travel', 'cleaning', 'return'], $gps);
    }

    public function test_with_cleaning_at_the_plant_the_truck_is_not_finished_when_it_is_back(): void
    {
        $stages = app(TripStages::class);
        $this->trip->forceFill(['cleaning_place' => 'plant'])->save();
        // Loading .. pouring recorded by Dispatch.
        foreach (['loading', 'qc', 'travel', 'insp', 'pouring'] as $s) {
            $this->assertTrue($stages->finish($this->trip, $s, ScheduleClock::now()->subMinutes(40), LiveTripStageEvent::ADMIN));
            $this->trip = $this->trip->fresh();
        }
        $this->assertSame('return', TripStages::current($this->trip));

        // Leaving the site does not end anything: the cleaning is at the plant. Back inside the plant ends the return.
        $this->at(self::SITE, 100, 30);
        $this->at(self::SITE, 3000, 20);
        $this->at(self::SITE, 4000, 19);
        $this->assertSame([], $this->check());
        $this->at(self::PLANT, 150, 6);
        $this->at(self::PLANT, 100, 5);
        $this->assertSame(['return'], $this->check());
        $this->assertSame('cleaning', TripStages::current($this->trip), 'cleaning at the plant is still to be done');
        $this->assertSame([], $this->check(), 'GPS does not end the cleaning');
    }

    public function test_a_trip_that_starts_away_from_the_plant_is_not_closed(): void
    {
        $this->at(self::PLANT, 5000, 10);
        $this->at(self::PLANT, 5200, 5);
        $this->assertSame([], $this->check(), 'it was never inside the plant, so it has not left it');
        $this->assertSame('loading', TripStages::current($this->trip));
    }

    public function test_the_first_update_of_a_stage_stays(): void
    {
        $stages = app(TripStages::class);
        $this->assertTrue($stages->finish($this->trip, 'loading', ScheduleClock::now()->subMinutes(30), LiveTripStageEvent::ADMIN));
        $this->trip = $this->trip->fresh();
        $this->assertTrue($stages->finish($this->trip, 'qc', ScheduleClock::now()->subMinutes(20), LiveTripStageEvent::ADMIN));
        $this->trip = $this->trip->fresh();
        $qcEnd = $this->trip->actual_qc_end;

        // The GPS sees the plant exit later: it must not change the recorded Plant QC.
        $this->at(self::PLANT, 20, 40);
        $this->at(self::PLANT, 900, 3);
        $this->at(self::PLANT, 1500, 1);
        $this->assertSame([], $this->check());
        $this->assertEquals($qcEnd, $this->trip->actual_qc_end);
        $this->assertFalse($stages->finish($this->trip, 'qc', ScheduleClock::now(), LiveTripStageEvent::GPS));
        $late = LiveTripStageEvent::where('trip_id', $this->trip->id)->where('stage', 'qc')->where('applied', false)->first();
        $this->assertNotNull($late, 'the late update is kept in the log');
        $this->assertSame('gps', $late->source);
    }

    public function test_a_place_uses_its_own_radius_else_the_default(): void
    {
        $order = $this->trip->order;
        // Default plant radius 300 m: a truck 400 m away has left. With a 500 m radius of its own it is still inside.
        $this->at(self::PLANT, 20, 40);
        $this->at(self::PLANT, 400, 3);
        $this->at(self::PLANT, 420, 1);
        CompanyLocation::withoutGlobalScopes()->where('id', $order->company_location_id)->update(['radius_m' => 500]);
        $this->trip = $this->trip->fresh();
        $this->assertSame([], $this->check(), 'inside the plant\'s own 500 m radius');

        CompanyLocation::withoutGlobalScopes()->where('id', $order->company_location_id)->update(['radius_m' => null]);
        $this->trip = $this->trip->fresh();
        $this->assertSame(['loading', 'qc'], $this->check(), 'outside the 300 m default');
    }

    public function test_nothing_changes_when_the_switch_is_off(): void
    {
        $this->settings->forceFill(['auto_stages' => false])->save();
        $poller = new \App\Services\Wialon\PositionPoller(new \App\Services\Wialon\NullLocationSink(), $this->detector);
        $this->assertFalse((bool) $this->settings->fresh()->auto_stages);
        $this->at(self::PLANT, 20, 40);
        $this->at(self::PLANT, 900, 3);
        $this->at(self::PLANT, 1500, 1);
        // The poller only calls the detector when the company switched it on.
        $out = $poller->run($this->settings->fresh(), []);
        $this->assertSame(0, $out['stages']);
        $this->assertSame('loading', TripStages::current($this->trip->fresh()));
    }

    public function test_nothing_changes_when_the_env_switch_is_off_even_if_the_company_switched_it_on(): void
    {
        config(['wialon.auto_stages_enabled' => false]);
        $this->assertTrue((bool) $this->settings->fresh()->auto_stages);
        $poller = new \App\Services\Wialon\PositionPoller(new \App\Services\Wialon\NullLocationSink(), $this->detector);
        $this->at(self::PLANT, 20, 40);
        $this->at(self::PLANT, 900, 3);
        $this->at(self::PLANT, 1500, 1);
        $out = $poller->run($this->settings->fresh(), []);
        $this->assertSame(0, $out['stages']);
        $this->assertSame('loading', TripStages::current($this->trip->fresh()), 'the stage changes only when the driver or Dispatch records it');
        $this->assertSame(0, \App\Models\LiveTripStageEvent::where('trip_id', $this->trip->id)->where('source', 'gps')->count());

        $this->artisan('wialon:forward')->expectsOutputToContain('switched off')->assertExitCode(0);
    }
}

<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\CompanyLocation;
use App\Models\CustomerProjectSite;
use App\Models\LiveOrder;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\LiveVehiclePosition;
use App\Models\Pump;
use App\Models\TransitMixer;
use App\Models\WialonSetting;
use App\Models\WialonUnit;
use App\Services\Stages\StageDetector;
use App\Services\Stages\TripStages;
use App\Services\Wialon\VehicleSync;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Loading starts at the plant; pouring starts and ends from the truck and its pump (15 m, standing, a minute);
 * a pump with its own GPS unit arrives at and leaves the site. Pumps and trucks without a GPS unit stay with Dispatch.
 * Runs on the local copy of the database inside a transaction that is rolled back:
 *   php artisan test tests/Feature/PumpStagesTest.php
 */
class PumpStagesTest extends TestCase
{
    use DatabaseTransactions;

    private const PLANT = [25.2000, 55.3000];
    private const SITE = [25.3200, 55.3000];

    private LiveOrder $order;
    private LiveOrderSchedule $trip;
    private LiveOrderPumpSchedule $job;
    private TransitMixer $mixer;
    private Pump $pump;
    private WialonSetting $settings;
    private StageDetector $detector;
    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wialon.auto_stages_enabled' => true]);
        $jobRow = LiveOrderPumpSchedule::where('group_company_id', 1)->where('status', 'Active')->get()
            ->first(fn ($j) => LiveOrderSchedule::where('order_id', $j->order_id)->where('status', 'Active')->count() >= 2);
        $order = $jobRow ? LiveOrder::find($jobRow->order_id) : null;
        $mixers = TransitMixer::withoutGlobalScopes()->where('group_company_id', 1)->whereNull('deleted_at')->get()->groupBy(fn ($m) => VehicleSync::nameKey($m->truck_name));
        $mixer = $mixers->filter(fn ($g, $k) => $k !== '' && $g->count() === 1 && preg_match('/^TM-\d+$/', $k))->map->first()->first();
        $pumps = Pump::withoutGlobalScopes()->where('group_company_id', 1)->whereNull('deleted_at')->get()->groupBy(fn ($p) => VehicleSync::nameKey($p->pump_name));
        $pump = $pumps->filter(fn ($g, $k) => $k !== '' && $g->count() === 1)->map->first()->first();
        if (! $order || ! $order->company_location_id || ! $order->site_id || ! $mixer || ! $pump) {
            $this->markTestSkipped('Needs a live order with a pump job, a plant and a site, a mixer named TM-<number> and a pump with a unique name.');
        }
        [$this->order, $this->mixer, $this->pump, $this->job] = [$order, $mixer, $pump, $jobRow];
        $this->now = ScheduleClock::now()->startOfMinute();
        WialonSetting::query()->delete();
        LiveVehiclePosition::query()->delete();
        $this->settings = WialonSetting::create(['group_company_id' => 1, 'token' => 't', 'enabled' => true, 'auto_stages' => true]);
        CompanyLocation::withoutGlobalScopes()->where('id', $order->company_location_id)->update(['latitude' => self::PLANT[0], 'longitude' => self::PLANT[1], 'radius_m' => null]);
        CustomerProjectSite::withoutGlobalScopes()->where('id', $order->site_id)->update(['latitude' => self::SITE[0], 'longitude' => self::SITE[1], 'radius_m' => null]);

        $this->trip = LiveOrderSchedule::where('order_id', $order->id)->where('status', 'Active')->orderBy('trip')->first();
        $clear = [];
        foreach (TripStages::STAGES as $s) {
            $clear += ["actual_{$s}_start" => null, "actual_{$s}_end" => null, "actual_{$s}_time" => null];
        }
        $this->trip->forceFill(array_merge($clear, ['transit_mixer' => $mixer->truck_name, 'transit_mixer_id' => null]))->save();
        $this->trip = $this->trip->fresh();
        // Every other trip of the order is far in the future, so none of them is "open".
        LiveOrderSchedule::where('order_id', $order->id)->where('id', '!=', $this->trip->id)->update(['transit_mixer' => 'TM-999999']);

        $jobClear = [];
        foreach (TripStages::PUMP_STAGES as $s) {
            $jobClear += ["actual_{$s}_start" => null, "actual_{$s}_end" => null, "actual_{$s}_time" => null];
        }
        $this->job->forceFill(array_merge($jobClear, ['pump' => $pump->pump_name, 'pump_id' => null]))->save();
        $this->job = $this->job->fresh();
        $this->detector = app(StageDetector::class);
    }

    private function linkPump(): void
    {
        WialonUnit::create(['group_company_id' => 1, 'wialon_id' => 8801, 'name' => $this->pump->pump_name, 'name_key' => VehicleSync::nameKey($this->pump->pump_name), 'code' => 'CP',
            'vehicle_type' => 'pump', 'vehicle_id' => $this->pump->id, 'link_source' => 'auto']);
    }

    private function pos(string $kind, int $id, array $place, float $metres, float $speed, int $secondsAgo): void
    {
        LiveVehiclePosition::create(['group_company_id' => 1, 'vehicle_type' => $kind, 'vehicle_id' => $id, 'wialon_id' => 1, 'latitude' => $place[0] + $metres / 111320, 'longitude' => $place[1],
            'speed_kmh' => $speed, 'recorded_at' => $this->now->copy()->subSeconds($secondsAgo), 'received_at' => now()]);
    }

    private function truck(array $place, float $metres, float $speed, int $secondsAgo): void
    {
        $this->pos('mixer', $this->mixer->id, $place, $metres, $speed, $secondsAgo);
    }

    private function checkTruck(): array
    {
        $r = $this->detector->check($this->trip, $this->mixer, $this->settings);
        $this->trip = $this->trip->fresh();

        return $r;
    }

    private function checkPump(): array
    {
        $r = $this->detector->check($this->job, $this->pump, $this->settings);
        $this->job = $this->job->fresh();

        return $r;
    }

    // ------------------------------------------------------------- loading

    public function test_loading_starts_when_the_truck_is_at_its_plant_not_long_before_its_time(): void
    {
        $this->trip->forceFill(['planned_loading_start' => $this->now->copy()->addMinutes(60)])->save();
        $this->truck(self::PLANT, 40, 0, 120);
        $this->truck(self::PLANT, 40, 0, 60);
        $this->trip = $this->trip->fresh();
        $this->assertSame([], $this->checkTruck(), 'an hour early: it waits at the plant');
        $this->assertNull($this->trip->actual_loading_start);

        $this->trip->forceFill(['planned_loading_start' => $this->now->copy()->addMinutes(10)])->save();
        $this->trip = $this->trip->fresh();
        $this->assertSame(['loading:start'], $this->checkTruck(), 'within 15 minutes of its time and at the plant');
        $this->assertSame('loading', TripStages::current($this->trip));
        $this->assertSame('gps', \App\Models\LiveTripStageEvent::where('trip_id', $this->trip->id)->where('stage', 'loading')->where('kind', 'start')->value('source'));
    }

    public function test_loading_does_not_start_away_from_the_plant_or_while_the_truck_is_still_on_an_earlier_trip(): void
    {
        $this->trip->forceFill(['planned_loading_start' => $this->now->copy()->subMinutes(5)])->save();
        $this->trip = $this->trip->fresh();
        $this->truck(self::PLANT, 3000, 40, 120);
        $this->truck(self::PLANT, 3100, 40, 60);
        $this->assertSame([], $this->checkTruck(), 'not at the plant');

        LiveVehiclePosition::query()->delete();
        $this->truck(self::PLANT, 40, 0, 120);
        $this->truck(self::PLANT, 40, 0, 60);
        // The truck's earlier trip is still open (returning).
        $other = LiveOrderSchedule::where('order_id', $this->order->id)->where('id', '!=', $this->trip->id)->first();
        $other->forceFill(['transit_mixer' => $this->mixer->truck_name, 'actual_loading_start' => $this->now->copy()->subHours(2), 'actual_return_end' => null])->save();
        $this->assertSame([], $this->checkTruck(), 'its earlier trip has not come back');

        $other->forceFill(['actual_return_end' => $this->now->copy()->subMinutes(30)])->save();
        $this->assertSame(['loading:start'], $this->checkTruck());
    }

    // ------------------------------------------------------------- pouring

    private function inInspection(): void
    {
        $this->trip->forceFill(['actual_loading_start' => $this->now->copy()->subMinutes(90), 'actual_loading_end' => $this->now->copy()->subMinutes(80), 'actual_qc_start' => $this->now->copy()->subMinutes(79),
            'actual_qc_end' => $this->now->copy()->subMinutes(70), 'actual_travel_start' => $this->now->copy()->subMinutes(69), 'actual_travel_end' => $this->now->copy()->subMinutes(20),
            'actual_insp_start' => $this->now->copy()->subMinutes(19)])->save();
        $this->trip = $this->trip->fresh();
        $this->assertSame('insp', TripStages::current($this->trip));
        // The pump of the order is installed: a truck cannot start pouring before (see PumpHoldTest).
        LiveOrderPumpSchedule::where('order_id', $this->trip->order_id)->update(['actual_install_end' => $this->now->copy()->subMinutes(10)]);
    }

    public function test_pouring_starts_when_the_truck_stands_within_15_m_of_its_pump_for_a_minute(): void
    {
        $this->inInspection();
        $this->linkPump();
        $this->pos('pump', $this->pump->id, self::SITE, 0, 0, 3600);   // the pump, parked at the site

        // 5 m from the pump, standing, but only for 30 seconds.
        $this->truck(self::SITE, 5, 0, 40);
        $this->truck(self::SITE, 5, 0, 10);
        $this->assertSame([], $this->checkTruck(), 'not yet a continuous minute');

        $this->truck(self::SITE, 5, 0, 130);   // earlier reading: it has been there for 2 minutes
        $this->assertSame(['insp'], $this->checkTruck());
        $this->assertSame('pouring', TripStages::current($this->trip));
        $this->assertEquals($this->now->copy()->subSeconds(130), Carbon::parse($this->trip->actual_insp_end), 'Site QC ends when the truck started standing at the pump');
    }

    public function test_pouring_does_not_start_when_the_truck_is_moving_or_too_far_or_the_pump_has_no_gps(): void
    {
        $this->inInspection();
        $this->pos('pump', $this->pump->id, self::SITE, 0, 0, 3600);
        foreach ([[5, 4], [40, 0]] as [$metres, $speed]) {
            LiveVehiclePosition::where('vehicle_type', 'mixer')->delete();
            $this->truck(self::SITE, $metres, $speed, 130);
            $this->truck(self::SITE, $metres, $speed, 70);
            $this->truck(self::SITE, $metres, $speed, 10);
            $this->linkPump();
            $this->assertSame([], $this->checkTruck(), "{$metres} m, {$speed} km/h");
            WialonUnit::query()->delete();
        }

        // Perfect at the pump, but the pump has no GPS unit: Dispatch records it.
        LiveVehiclePosition::where('vehicle_type', 'mixer')->delete();
        $this->truck(self::SITE, 5, 0, 130);
        $this->truck(self::SITE, 5, 0, 70);
        $this->truck(self::SITE, 5, 0, 10);
        $this->assertSame([], $this->checkTruck());
        $this->assertSame('insp', TripStages::current($this->trip));
    }

    public function test_pouring_ends_when_the_truck_leaves_its_pump(): void
    {
        $this->inInspection();
        $this->linkPump();
        $this->pos('pump', $this->pump->id, self::SITE, 0, 0, 7200);
        app(TripStages::class)->finish($this->trip, 'insp', $this->now->copy()->subMinutes(15), 'admin');
        $this->trip = $this->trip->fresh();
        $this->assertSame('pouring', TripStages::current($this->trip));

        $this->truck(self::SITE, 5, 0, 600);        // at the pump while pouring
        $this->truck(self::SITE, 20, 3, 120);       // moving a little, still close
        $this->assertSame([], $this->checkTruck(), 'still near the pump');
        $this->truck(self::SITE, 80, 6, 90);
        $this->truck(self::SITE, 200, 10, 30);
        $this->assertSame(['pouring'], $this->checkTruck());
        $this->assertSame('cleaning', TripStages::current($this->trip));
    }

    public function test_pouring_does_not_end_if_the_truck_was_never_at_the_pump(): void
    {
        $this->inInspection();
        $this->linkPump();
        $this->pos('pump', $this->pump->id, self::SITE, 0, 0, 7200);
        app(TripStages::class)->finish($this->trip, 'insp', $this->now->copy()->subMinutes(15), 'admin');
        $this->trip = $this->trip->fresh();
        $this->truck(self::SITE, 300, 5, 120);
        $this->truck(self::SITE, 320, 5, 60);
        $this->assertSame([], $this->checkTruck(), 'it was never at the pump: Dispatch decides');
    }

    // ---------------------------------------------------------------- pump

    public function test_a_pump_with_its_own_gps_arrives_at_and_leaves_the_site(): void
    {
        $this->linkPump();
        $this->job->forceFill(['actual_qc_start' => $this->now->copy()->subMinutes(60), 'actual_qc_end' => $this->now->copy()->subMinutes(50), 'actual_travel_start' => $this->now->copy()->subMinutes(49)])->save();
        $this->job = $this->job->fresh();
        $this->assertSame('travel', TripStages::current($this->job));

        $this->pos('pump', $this->pump->id, self::SITE, 3000, 30, 300);
        $this->pos('pump', $this->pump->id, self::SITE, 2000, 30, 240);
        $this->assertSame([], $this->checkPump(), 'still on the way');
        $this->pos('pump', $this->pump->id, self::SITE, 30, 5, 120);
        $this->pos('pump', $this->pump->id, self::SITE, 10, 0, 60);
        $this->assertSame(['travel'], $this->checkPump());
        $this->assertSame('insp', TripStages::current($this->job));

        // Inspection, installation and pouring done by Dispatch, cleaning, then the pump drives away.
        foreach (['insp', 'install', 'pouring'] as $s) {
            app(TripStages::class)->finish($this->job, $s, $this->now->copy()->subMinutes(30), 'admin');
            $this->job = $this->job->fresh();
        }
        $this->assertSame('cleaning', TripStages::current($this->job));
        $this->pos('pump', $this->pump->id, self::SITE, 3000, 30, 20);
        $this->pos('pump', $this->pump->id, self::SITE, 4000, 30, 10);
        $this->assertSame(['cleaning'], $this->checkPump());
        $this->assertSame('return', TripStages::current($this->job));
    }
}

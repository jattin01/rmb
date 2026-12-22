<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\Driver;
use App\Models\DriverDevice;
use App\Models\DriverNotification;
use App\Models\LiveOrderSchedule;
use App\Models\LiveVehiclePosition;
use App\Models\TransitMixer;
use App\Models\WialonUnit;
use App\Services\DriverApp\DriverNotifier;
use App\Services\DriverApp\DriverPush;
use App\Services\Stages\TripStages;
use App\Services\Wialon\LiveTrucks;
use App\Services\Wialon\OrderTracking;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * The phone of the driver app as a vehicle's position on the Live Trucks map and in the order tracking (GPS first, the phone when
 * there is none), and the push notifications of the driver app (Firebase). Runs on the local copy of the database inside a
 * transaction that is rolled back.
 *   php artisan test tests/Feature/PhonePositionAndPushTest.php
 */
class PhonePositionAndPushTest extends TestCase
{
    use DatabaseTransactions;

    private TransitMixer $truck;
    private int $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->truck = TransitMixer::where('status', 'Active')->whereNotNull('group_company_id')->where('truck_name', '!=', '')->first() ?? new TransitMixer();
        if (! $this->truck->exists) {
            $this->markTestSkipped('Needs a truck in the local database copy.');
        }
        $this->company = (int) $this->truck->group_company_id;
        WialonUnit::where('vehicle_type', 'mixer')->where('vehicle_id', $this->truck->id)->delete();
        LiveVehiclePosition::where('vehicle_type', 'mixer')->where('vehicle_id', $this->truck->id)->delete();
    }

    private function phonePoint(int $minutesAgo = 1, float $lat = 25.2, float $lng = 55.3): LiveVehiclePosition
    {
        return LiveVehiclePosition::create(['group_company_id' => $this->company, 'vehicle_type' => 'mixer', 'vehicle_id' => $this->truck->id, 'wialon_id' => 0,
            'latitude' => $lat, 'longitude' => $lng, 'speed_kmh' => 36.4, 'recorded_at' => ScheduleClock::now()->subMinutes($minutesAgo), 'received_at' => ScheduleClock::now()]);
    }

    private function unit(?int $positionMinutesAgo): WialonUnit
    {
        return WialonUnit::create(['group_company_id' => $this->company, 'wialon_id' => 880011, 'name' => $this->truck->truck_name, 'name_key' => 'k' . $this->truck->id,
            'vehicle_type' => 'mixer', 'vehicle_id' => $this->truck->id, 'last_lat' => $positionMinutesAgo === null ? null : 25.0, 'last_lng' => $positionMinutesAgo === null ? null : 55.0,
            'last_position_at' => $positionMinutesAgo === null ? null : ScheduleClock::now()->subMinutes($positionMinutesAgo)]);
    }

    private function onMap(): ?array
    {
        $data = app(LiveTrucks::class)->forCompany($this->company);

        return collect($data['vehicles'])->firstWhere('name', $this->truck->truck_name);
    }

    // ---------------------------------------------------------------- the Live Trucks map

    public function test_a_truck_with_no_gps_unit_is_on_the_map_at_the_position_of_the_phone(): void
    {
        $this->assertNull($this->onMap(), 'no unit, no phone: not on the map');
        $this->phonePoint();

        $v = $this->onMap();

        $this->assertNotNull($v);
        $this->assertSame('phone', $v['source']);
        $this->assertTrue($v['live']);
        $this->assertEquals(25.2, $v['lat']);
        $this->assertSame(36, $v['speedKmh']);
        $others = collect(app(LiveTrucks::class)->forCompany($this->company)['others'])->pluck('name');
        $this->assertFalse($others->contains($this->truck->truck_name), 'it is no longer in the list of trucks without a position');
    }

    public function test_the_gps_unit_comes_first_the_phone_only_when_the_unit_is_silent_and_the_phone_is_newer(): void
    {
        $this->unit(1);                                  // GPS fresh
        $this->phonePoint(0, 26.0, 56.0);                // the phone is newer, but the GPS is live
        $this->assertSame('wialon', $this->onMap()['source']);
        $this->assertEquals(25.0, $this->onMap()['lat']);

        WialonUnit::where('vehicle_id', $this->truck->id)->where('vehicle_type', 'mixer')->update(['last_position_at' => ScheduleClock::now()->subMinutes(30)]);   // GPS silent
        $v = $this->onMap();
        $this->assertSame('phone', $v['source']);
        $this->assertEquals(26.0, $v['lat']);
        $this->assertTrue($v['live']);

        // A phone older than the silent GPS does not take over.
        LiveVehiclePosition::where('vehicle_id', $this->truck->id)->update(['recorded_at' => ScheduleClock::now()->subHours(2)]);
        $this->assertSame('wialon', $this->onMap()['source']);
        $this->assertFalse($this->onMap()['live']);
    }

    public function test_a_unit_with_no_position_yet_shows_the_phone(): void
    {
        $this->unit(null);
        $this->phonePoint();

        $v = $this->onMap();

        $this->assertSame('phone', $v['source']);
        $this->assertEquals(25.2, $v['lat']);
    }

    // ---------------------------------------------------------------- the order tracking

    public function test_the_order_tracking_shows_the_phone_of_a_truck_on_a_running_trip(): void
    {
        $trip = LiveOrderSchedule::where('status', 'Active')->where('group_company_id', $this->company)->whereHas('order')->latest('id')->first();
        if (! $trip) {
            $this->markTestSkipped('Needs a live trip of the company.');
        }
        $now = ScheduleClock::now();
        $cols = ['transit_mixer_id' => $this->truck->id, 'transit_mixer' => $this->truck->truck_name, 'actual_return_end' => null, 'actual_return_start' => null];
        foreach (TripStages::STAGES as $s) {
            $cols["actual_{$s}_start"] = $cols["actual_{$s}_end"] = null;
        }
        $cols['actual_loading_start'] = $now->copy()->subMinutes(20);
        $trip->forceFill($cols)->save();
        LiveOrderSchedule::where('order_id', $trip->order_id)->where('id', '!=', $trip->id)->update(['status' => 'Inactive']);
        $find = fn () => collect(app(OrderTracking::class)->forOrder($trip->order)['trucks'])->firstWhere('tripId', $trip->id);

        $this->assertSame('no_unit', $find()['state']);

        $this->phonePoint(1);
        $row = $find();
        $this->assertSame('live', $row['state']);
        $this->assertSame('phone', $row['source']);
        $this->assertEquals(25.2, $row['lat']);

        $this->unit(1);   // a live GPS unit takes over
        $this->assertSame('wialon', $find()['source']);
    }

    // ---------------------------------------------------------------- the live screens (Firestore)

    public function test_a_truck_that_the_phone_drives_is_published_to_the_live_screens_and_a_truck_with_a_live_unit_is_not(): void
    {
        $trip = LiveOrderSchedule::where('status', 'Active')->where('group_company_id', $this->company)->whereHas('order')->latest('id')->first();
        $driver = Driver::where('status', 'Active')->where('group_company_id', $this->company)->first();
        if (! $trip || ! $driver) {
            $this->markTestSkipped('Needs a live trip and a driver of the company.');
        }
        $driver->forceFill(['active_vehicle_type' => 'truck', 'active_vehicle_id' => $this->truck->id]);
        $sink = new class implements \App\Services\Wialon\LocationSink {
            public array $seen = [];
            public function publish(array $fresh): void { array_push($this->seen, ...$fresh); }
            public function finished(array $trips): void {}
        };
        $this->app->instance(\App\Services\Wialon\LocationSink::class, $sink);
        $point = ['latitude' => 25.2, 'longitude' => 55.3, 'speed' => 10.0, 'heading' => 90.0, 'recorded_at' => ScheduleClock::now()->subMinute()->format('Y-m-d H:i:s')];

        (new \App\Services\DriverApp\PhoneLocation())->record($driver, $trip, [$point]);   // no unit: the phone drives

        $this->assertCount(1, $sink->seen);
        $this->assertSame('phone', $sink->seen[0]['source']);
        $this->assertSame($trip->id, $sink->seen[0]['trip']->id);
        $this->assertEquals(36.0, $sink->seen[0]['speed']);

        $this->unit(1);   // a live GPS unit: the phone does not publish
        $sink->seen = [];
        (new \App\Services\DriverApp\PhoneLocation())->record($driver, $trip, [['recorded_at' => ScheduleClock::now()->format('Y-m-d H:i:s')] + $point]);
        $this->assertSame([], $sink->seen);
    }

    // ---------------------------------------------------------------- push

    private function driverWithDevices(): Driver
    {
        $driver = Driver::where('status', 'Active')->first() ?? new Driver();
        if (! $driver->exists) {
            $this->markTestSkipped('Needs a driver.');
        }
        DriverDevice::where('driver_id', $driver->id)->delete();
        foreach (['good-token', 'dead-token'] as $t) {
            DriverDevice::create(['driver_id' => $driver->id, 'token' => $t, 'platform' => 'android', 'status' => 'Active']);
        }

        return $driver;
    }

    private function fakeFirebase(array &$seen): \Closure
    {
        return function () use (&$seen) {
            return new class($seen) {
                public function __construct(private array &$seen) {}

                public function sendMulticast($message, $tokens)
                {
                    $this->seen = ['tokens' => $tokens, 'message' => $message->jsonSerialize()];

                    return new class {
                        public function validTokens(): array { return ['good-token']; }
                        public function invalidTokens(): array { return ['dead-token']; }
                        public function unknownTokens(): array { return []; }
                    };
                }
            };
        };
    }

    public function test_nothing_is_sent_and_nothing_fails_while_no_firebase_key_is_set(): void
    {
        $driver = $this->driverWithDevices();
        config(['firebase.projects.driver.credentials' => null]);

        $this->assertFalse(DriverPush::configured());
        $this->assertSame(0, (new DriverPush())->send($driver->id, 'T', 'B'));
        $this->assertSame(2, DriverDevice::where('driver_id', $driver->id)->where('status', 'Active')->count(), 'the tokens are kept');
    }

    public function test_a_push_goes_to_the_phones_of_the_driver_and_a_dead_token_is_switched_off(): void
    {
        $driver = $this->driverWithDevices();
        $seen = [];

        $sent = (new DriverPush($this->fakeFirebase($seen)))->send($driver->id, 'New trip assigned', 'Order 1 · trip 2', ['category' => 'trip_assigned', 'tripId' => 7, 'none' => null]);

        $this->assertSame(1, $sent);
        $this->assertEqualsCanonicalizing(['good-token', 'dead-token'], $seen['tokens']);
        $this->assertSame('New trip assigned', $seen['message']['notification']['title']);
        $this->assertSame(['category' => 'trip_assigned', 'tripId' => '7'], $seen['message']['data']);
        $this->assertSame('Invalid', DriverDevice::where('token', 'dead-token')->value('status'));
        $this->assertSame('Active', DriverDevice::where('token', 'good-token')->value('status'));
        // A switched off token is not tried again.
        $seen = [];
        (new DriverPush($this->fakeFirebase($seen)))->send($driver->id, 'T', 'B');
        $this->assertSame(['good-token'], $seen['tokens']);
    }

    public function test_a_new_trip_is_pushed_to_the_driver_when_the_notification_is_written(): void
    {
        $driver = $this->driverWithDevices();
        $seen = [];
        $this->app->instance(DriverPush::class, new DriverPush($this->fakeFirebase($seen)));
        $trip = LiveOrderSchedule::where('status', 'Active')->whereHas('order')->latest('id')->first();
        if (! $trip) {
            $this->markTestSkipped('Needs a live trip.');
        }
        $cols = ['driver_id' => $driver->id, 'transit_mixer_id' => $this->truck->id, 'schedule_date' => ScheduleClock::now()->toDateString(), 'driver_response' => null,
            'actual_loading_start' => null, 'planned_loading_start' => ScheduleClock::now()->addHours(3)];
        $trip->forceFill($cols)->save();
        DriverNotification::where('driver_id', $driver->id)->delete();

        app(DriverNotifier::class)->run();

        $this->assertSame('trip_assigned', $seen['message']['data']['category']);
        $this->assertSame((string) $trip->id, $seen['message']['data']['tripId']);
        $this->assertStringContainsString('assigned', $seen['message']['notification']['title']);
    }
}

<?php

namespace App\Services\Wialon;

use App\Helpers\ConstantHelper;
use App\Models\CompanyLocation;
use App\Models\CustomerProjectSite;
use App\Models\LiveOrder;
use App\Support\FirestoreCollections;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Publishes a truck's Wialon position to the Firestore document the admin tracking screens already
 * listen to:  {driver_locations}/orderId_{live order}/drivers/t{trip}
 * (collection name from FirestoreCollections, never the plain driver_locations).
 *
 * The document has the shape the screens read (id = trip id, driver_id, transit_mixer_location,
 * transit_mixer_detail); the order document holds the start (plant) and end (site) points.
 * Pumps are not shown on those screens, so only trucks are published. Any Firestore failure is
 * logged and skipped.
 */
class FirestoreLocationSink implements LocationSink
{
    public function publish(array $fresh): void
    {
        try {
            $db = app('firebase.firestore')->database();
            $collection = FirestoreCollections::driverLocations();

            foreach ($fresh as $f) {
                if ($f['kind'] !== 'mixer') {
                    continue;
                }
                $trip = $f['trip'];
                $mixer = $f['vehicle'];
                $order = $db->collection($collection)->document('orderId_' . $trip->order_id);
                $this->ensureOrderDocument($order, (int) $trip->order_id);

                $driver = $trip->driver_id ? $trip->driver_details : null;
                $order->collection('drivers')->document('t' . $trip->id)->set([
                    'id'                     => (int) $trip->id,
                    'order_id'               => (int) $trip->order_id,
                    'transit_mixer_id'       => (int) $mixer->id,
                    'driver_id'              => $trip->driver_id ? (int) $trip->driver_id : 'tm' . $mixer->id,
                    'batching_qty'           => $trip->batching_qty,
                    'planned_travel_start'   => $trip->planned_travel_start ? (string) $trip->planned_travel_start : null,
                    'planned_travel_end'     => $trip->planned_travel_end ? (string) $trip->planned_travel_end : null,
                    'driver_details'         => $driver ? $driver->only('id', 'code', 'name', 'email_id', 'phone') : null,
                    'transit_mixer_detail'   => $mixer->only('id', 'truck_name', 'registration_no', 'truck_capacity'),
                    'transit_mixer_location' => ['id' => 1, 'transit_mixer_id' => (int) $mixer->id, 'latitude' => $f['lat'], 'longitude' => $f['lng']],
                    'speed_kmh'              => $f['speed'],
                    'recorded_at'            => $f['at']->format('Y-m-d H:i:s'),
                    'recorded_ts'            => $f['ts'] ?? null,   // Wialon's own unix time: the screens tell how old it is
                    'source'                 => $f['source'] ?? 'wialon',
                    'current_activity'       => self::activity($trip),
                    'is_show_on_map'         => true,
                ], ['merge' => true]);
            }
        } catch (\Throwable $e) {
            Log::warning('[Wialon] Firestore live position not published: ' . $e->getMessage());
        }
    }

    /** A trip that is back: its document is removed once, so the truck leaves the map. */
    public function finished(array $trips): void
    {
        try {
            $db = app('firebase.firestore')->database();
            foreach ($trips as $trip) {
                if (! Cache::add('wialon-fs-done:' . $trip->id, true, now()->addDay())) {
                    continue;
                }
                $db->collection(FirestoreCollections::driverLocations())->document('orderId_' . $trip->order_id)
                    ->collection('drivers')->document('t' . $trip->id)->delete();
            }
        } catch (\Throwable $e) {
            Log::warning('[Wialon] Firestore live position not removed: ' . $e->getMessage());
        }
    }

    /** The order's start (plant) and end (site) points, written once an hour per order. */
    private function ensureOrderDocument($orderDocument, int $liveOrderId): void
    {
        if (! Cache::add('wialon-fs-order:' . $liveOrderId, true, now()->addHour())) {
            return;
        }
        $live = LiveOrder::find($liveOrderId);
        $start = $live ? CompanyLocation::find($live->company_location_id) : null;
        $end = $live ? CustomerProjectSite::find($live->site_id) : null;
        if ($start && $end) {
            $orderDocument->set([
                'start_point' => ['latitude' => (float) $start->latitude, 'longitude' => (float) $start->longitude],
                'end_point'   => ['latitude' => (float) $end->latitude, 'longitude' => (float) $end->longitude],
            ], ['merge' => true]);
        }
    }

    /** The trip's current stage, from the latest actual_*_start that is set. */
    public static function activity($trip): ?string
    {
        $stages = [
            'actual_return_start'   => ConstantHelper::RETURN,
            'actual_cleaning_start' => ConstantHelper::CLEAN_ON_SITE,
            'actual_pouring_start'  => ConstantHelper::POURING,
            'actual_insp_start'     => ConstantHelper::ON_SITE_INSP,
            'actual_travel_start'   => ConstantHelper::ON_SITE_TRAVEL,
            'actual_qc_start'       => ConstantHelper::INTERNAL_QC,
            'actual_loading_start'  => ConstantHelper::BATCHING,
        ];
        foreach ($stages as $column => $label) {
            if (! empty($trip->{$column})) {
                return $label;
            }
        }

        return null;
    }
}

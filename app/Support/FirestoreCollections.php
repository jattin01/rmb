<?php

namespace App\Support;

/**
 * Names of the Firestore collections the Optimizer writes for the live map
 * (config/firebase.php -> collections). The client's Firebase project also holds
 * another team's data under the plain names (driver_locations, live_orders), so the
 * defaults are af_driver_locations / af_live_orders and the old names are never used.
 */
class FirestoreCollections
{
    public static function driverLocations(): string
    {
        return (string) (config('firebase.collections.driver_locations') ?: 'af_driver_locations');
    }

    public static function liveOrders(): string
    {
        return (string) (config('firebase.collections.live_orders') ?: 'af_live_orders');
    }
}

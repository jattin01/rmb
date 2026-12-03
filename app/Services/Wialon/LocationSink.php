<?php

namespace App\Services\Wialon;

/**
 * Where a new Wialon position of a vehicle on a live trip is shown live (the admin tracking screens
 * and, later, the customer app). The position is always stored in the database first; a sink only
 * publishes it and must never break the poller.
 */
interface LocationSink
{
    /**
     * @param  array<int, array{kind:string, trip:\Illuminate\Database\Eloquent\Model, vehicle:\Illuminate\Database\Eloquent\Model,
     *                          lat:float, lng:float, speed:?float, course:?float, at:\Carbon\Carbon}>  $fresh  one entry per trip with a new position
     */
    public function publish(array $fresh): void;

    /**
     * Trips that are back at the plant: their live position is taken off the screens.
     *
     * @param  array<int, \Illuminate\Database\Eloquent\Model>  $trips
     */
    public function finished(array $trips): void;
}

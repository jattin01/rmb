<?php

namespace App\Services\Wialon;

/** No live publishing: positions are only stored in the database. */
class NullLocationSink implements LocationSink
{
    public function publish(array $fresh): void
    {
    }

    public function finished(array $trips): void
    {
    }
}

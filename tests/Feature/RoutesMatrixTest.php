<?php

namespace Tests\Feature;

use App\Helpers\CustomerProjectSiteHelper;
use App\Services\Maps\RoutesMatrix;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Distances come from the Google Routes API and are given in the shape the Distance Matrix gave, so the code that
 * reads them is unchanged.
 */
class RoutesMatrixTest extends TestCase
{
    public function test_a_routes_answer_is_turned_into_the_distance_matrix_shape(): void
    {
        Http::fake(['routes.googleapis.com/*' => Http::response([
            ['originIndex' => 0, 'destinationIndex' => 0, 'status' => [], 'distanceMeters' => 26800, 'duration' => '1544s', 'condition' => 'ROUTE_EXISTS'],
            ['originIndex' => 0, 'destinationIndex' => 1, 'status' => [], 'condition' => 'ROUTE_NOT_FOUND'],
        ])]);

        $data = RoutesMatrix::get(['key' => 'k', 'origins' => '25.0,55.1', 'destinations' => '25.1,55.2|10,10']);

        $this->assertSame('OK', $data['status']);
        $this->assertSame(['status' => 'OK', 'distance' => ['value' => 26800], 'duration' => ['value' => 1544]], $data['rows'][0]['elements'][0]);
        $this->assertSame('ZERO_RESULTS', $data['rows'][0]['elements'][1]['status']);
        Http::assertSent(fn ($r) => $r->hasHeader('X-Goog-Api-Key', 'k')
            && $r['origins'][0]['waypoint']['location']['latLng'] === ['latitude' => 25.0, 'longitude' => 55.1]
            && count($r['destinations']) === 2 && $r['travelMode'] === 'DRIVE');
    }

    public function test_a_google_refusal_gives_no_distance_and_the_helper_returns_null(): void
    {
        Http::fake(['routes.googleapis.com/*' => Http::response(['error' => ['status' => 'PERMISSION_DENIED']], 403)]);

        $this->assertNull(RoutesMatrix::get(['key' => 'k', 'origins' => '25,55', 'destinations' => '25.1,55.1']));

        $call = new \ReflectionMethod(CustomerProjectSiteHelper::class, 'distanceMatrix');
        $call->setAccessible(true);
        $this->assertNull($call->invoke(null, ['key' => 'k', 'origins' => '25,55', 'destinations' => '25.1,55.1']));
    }
}

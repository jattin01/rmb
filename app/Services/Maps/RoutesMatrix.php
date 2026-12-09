<?php

namespace App\Services\Maps;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Distances and travel times from the Google Routes API (computeRouteMatrix), which replaces the Distance Matrix
 * API Google no longer enables for new projects.
 *
 * It takes the same parameters the Distance Matrix call took (key, origins and destinations as "lat,lng|lat,lng")
 * and returns the same shape (status, rows[origin].elements[destination] with status, distance.value in metres and
 * duration.value in seconds), so the code that reads the distance does not change.
 */
class RoutesMatrix
{
    public static function url(): string
    {
        return rtrim((string) (config('app.google_routes_api_base_url') ?: 'https://routes.googleapis.com'), '/') . '/distanceMatrix/v2:computeRouteMatrix';
    }

    /** The HTTP call: throws like Http does on a connection problem; the caller decides about retries and logs. */
    public static function request(array $queryParams, int $timeout = 20, int $connectTimeout = 10, int $retries = 1): Response
    {
        $http = Http::connectTimeout($connectTimeout)->timeout($timeout)->acceptJson()->withHeaders([
            'X-Goog-Api-Key'   => (string) ($queryParams['key'] ?? ''),
            'X-Goog-FieldMask' => 'originIndex,destinationIndex,distanceMeters,duration,status,condition',
        ]);
        if ($retries > 1) {
            $http = $http->retry($retries, 1000, null, false);
        }

        return $http->post(self::url(), [
            'origins'      => self::waypoints($queryParams['origins'] ?? ''),
            'destinations' => self::waypoints($queryParams['destinations'] ?? ''),
            'travelMode'   => 'DRIVE',
        ]);
    }

    /** The Distance Matrix shape of a Routes response (null when it is not a list of elements). */
    public static function legacy(Response $response, int $origins, int $destinations): ?array
    {
        $elements = $response->json();
        if (! $response->successful() || ! is_array($elements)) {
            return null;
        }
        $rows = array_fill(0, max($origins, 1), ['elements' => array_fill(0, max($destinations, 1), ['status' => 'NOT_FOUND'])]);
        foreach ($elements as $e) {
            if (! is_array($e) || ! isset($e['originIndex'], $e['destinationIndex'])) {
                continue;
            }
            $ok = ($e['condition'] ?? null) === 'ROUTE_EXISTS' && empty($e['status']);
            $cell = ['status' => $ok ? 'OK' : (($e['condition'] ?? null) === 'ROUTE_NOT_FOUND' ? 'ZERO_RESULTS' : 'NOT_FOUND')];
            if ($ok) {
                $cell['distance'] = ['value' => (int) ($e['distanceMeters'] ?? 0)];
                $cell['duration'] = ['value' => (int) rtrim((string) ($e['duration'] ?? '0'), 's')];
            }
            $rows[(int) $e['originIndex']]['elements'][(int) $e['destinationIndex']] = $cell;
        }

        return ['status' => 'OK', 'rows' => array_values($rows)];
    }

    /** One call with the Distance Matrix parameters: the Distance Matrix shape, or null when Google gives no answer. */
    public static function get(array $queryParams, int $timeout = 20, int $connectTimeout = 10, int $retries = 1): ?array
    {
        return self::legacy(self::request($queryParams, $timeout, $connectTimeout, $retries),
            count(self::points($queryParams['origins'] ?? '')), count(self::points($queryParams['destinations'] ?? '')));
    }

    /** @return array<int, array{0: float, 1: float}> */
    private static function points(string $list): array
    {
        $out = [];
        foreach (array_filter(explode('|', $list), fn ($p) => trim($p) !== '') as $p) {
            [$lat, $lng] = array_pad(explode(',', $p), 2, null);
            $out[] = [(float) $lat, (float) $lng];
        }

        return $out;
    }

    private static function waypoints(string $list): array
    {
        return array_map(fn ($p) => ['waypoint' => ['location' => ['latLng' => ['latitude' => $p[0], 'longitude' => $p[1]]]]], self::points($list));
    }
}

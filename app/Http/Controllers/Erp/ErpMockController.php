<?php

namespace App\Http\Controllers\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\ErpMockData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The mock ERP: answers like the RMB Integration API v2.0 (GET /api/v1/{resource}) with made-up records, so the ERP work
 * goes on without RMB's key. Routes exist only when ERP_MOCK_ENABLED is true and the app is not in production.
 *
 * Behaves like the document says: X-API-Key required (401), limit 1 to 500 and offset 0 or more (422), only exposed field
 * names as equality filters (400), 60 requests a minute (429 with Retry-After), envelope {data,total,limit,offset}.
 */
class ErpMockController extends Controller
{
    public function index(Request $request, string $resource): JsonResponse
    {
        if (! hash_equals((string) config('erp.mock.key'), (string) $request->header('X-API-Key'))) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        if (! in_array($resource, (array) config('erp.resources'), true)) {
            return response()->json(['error' => 'Not found'], 404);
        }
        if ($retry = $this->rateLimited()) {
            return response()->json(['error' => 'Too many requests'], 429)->header('Retry-After', (string) $retry);
        }

        $query = $request->query();
        $limit = $query['limit'] ?? 100;
        $offset = $query['offset'] ?? 0;
        unset($query['limit'], $query['offset']);
        if (! ctype_digit((string) $limit) || ! ctype_digit((string) $offset) || (int) $limit < 1 || (int) $limit > 500) {
            return response()->json(['error' => 'Invalid pagination'], 422);
        }

        $records = ErpMockData::records($resource);
        $fields = $records ? array_keys($records[0]) : [];
        foreach ($query as $name => $value) {
            if (! in_array($name, $fields, true) || ! is_scalar($value)) {
                return response()->json(['error' => "Unsupported filter {$name}"], 400);
            }
            $records = array_values(array_filter($records, fn ($r) => (string) $r[$name] === (string) $value));
        }

        return response()->json([
            'data'   => array_slice($records, (int) $offset, (int) $limit),
            'total'  => count($records),
            'limit'  => (int) $limit,
            'offset' => (int) $offset,
        ]);
    }

    /** Seconds to wait when the last minute already had 60 calls; null otherwise. */
    private function rateLimited(): ?int
    {
        $now = microtime(true);
        $calls = array_values(array_filter((array) Cache::get('erp:mock:calls', []), fn ($t) => $t > $now - 60));
        if (count($calls) >= 60) {
            return max(1, (int) ceil($calls[0] + 60 - $now));
        }
        $calls[] = $now;
        Cache::put('erp:mock:calls', $calls, 120);

        return null;
    }
}

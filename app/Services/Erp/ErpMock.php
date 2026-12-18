<?php

namespace App\Services\Erp;

use App\Http\Controllers\Erp\ErpMockController;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * The mock ERP inside this process (no web address, no .env change): the commands use it with --mock to show what they do without
 * the key. Not in production.
 */
class ErpMock
{
    public const KEY = 'mock-key';
    public const URL = 'https://erp.mock';

    /** A client whose calls are answered by the mock ERP. */
    public static function client(): ErpClient
    {
        config(['erp.base_url' => self::URL, 'erp.api_key' => self::KEY, 'erp.mock.key' => self::KEY, 'erp.requests_per_minute' => 1000]);
        Http::fake(function (ClientRequest $request) {
            $parts = parse_url($request->url());
            parse_str($parts['query'] ?? '', $query);
            $resource = basename($parts['path']);
            $inner = Request::create('/x', 'GET', $query, [], [], ['HTTP_X_API_KEY' => $request->header('X-API-Key')[0] ?? '']);
            $response = app(ErpMockController::class)->index($inner, $resource);

            return Http::response($response->getContent(), $response->getStatusCode(), ['Retry-After' => $response->headers->get('Retry-After') ?? '']);
        });

        return new ErpClient(fn () => null, null, self::URL, self::KEY);
    }
}

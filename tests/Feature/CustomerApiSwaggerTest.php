<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The Swagger docs of the customer app API (public/api/customer/swagger) and the routes (/api/customer/v1) must say the same:
 * every documented endpoint is a route, and every route is documented.
 *   php artisan test tests/Feature/CustomerApiSwaggerTest.php
 */
class CustomerApiSwaggerTest extends TestCase
{
    private function spec(): array
    {
        return json_decode(file_get_contents(public_path('api/customer/swagger/openapi.json')), true);
    }

    /** @return string[] "METHOD /path" of the routes of the customer app API */
    private function routes(): array
    {
        $out = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/customer/v1/')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $out[] = $method . ' /' . substr($route->uri(), strlen('api/customer/v1/'));
            }
        }
        sort($out);

        return $out;
    }

    public function test_every_documented_endpoint_is_a_route_and_every_route_is_documented(): void
    {
        $documented = [];
        foreach ($this->spec()['paths'] as $path => $item) {
            foreach (array_keys($item) as $method) {
                // The spec writes {notificationId}, the route {id}: only the shape of the path counts.
                $documented[] = strtoupper($method) . ' ' . preg_replace('/\{[^}]+\}/', '{x}', $path);
            }
        }
        $routes = array_map(fn ($r) => preg_replace('/\{[^}]+\}/', '{x}', $r), $this->routes());
        sort($documented);
        sort($routes);

        $this->assertSame([], array_values(array_diff($documented, $routes)), 'documented but there is no such route');
        $this->assertSame([], array_values(array_diff($routes, $documented)), 'a route that is not in the Swagger docs');
    }

    public function test_the_spec_names_the_optimizer_and_has_nothing_the_optimizer_does_not_have(): void
    {
        $spec = $this->spec();

        $this->assertStringContainsString('Optimizer', $spec['info']['title']);
        $this->assertSame('https://rmb.testingenv.co.in/api/customer/v1', $spec['servers'][0]['url']);
        foreach (array_keys($spec['paths']) as $path) {
            $this->assertDoesNotMatchRegularExpression('#sign-up|passcode|guest|kyc|payments|wallet|invoices|cash#', $path, 'a Cash-only path: ' . $path);
        }
    }

    public function test_the_console_pages_open(): void
    {
        $this->get('/api-docs/customer')->assertOk();
        $this->getJson('/api-docs/spec/customer')->assertOk()->assertJsonPath('info.title', 'RMB Optimizer -- Customer API (v1)');
    }
}

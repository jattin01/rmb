<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The Swagger docs of the driver app API (public/api/driver/swagger) and the routes (/api/driver/v1) must say the same:
 * every documented endpoint is a route, and every route is documented.
 *   php artisan test tests/Feature/DriverApiSwaggerTest.php
 */
class DriverApiSwaggerTest extends TestCase
{
    private function spec(): array
    {
        return json_decode(file_get_contents(public_path('api/driver/swagger/openapi.json')), true);
    }

    /** @return string[] "METHOD /path" of the routes of the driver app API */
    private function routes(): array
    {
        $out = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/driver/v1/')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $out[] = $method . ' /' . substr($route->uri(), strlen('api/driver/v1/'));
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
                // The spec writes {tripId}, the route {id}: only the shape of the path counts.
                $documented[] = strtoupper($method) . ' ' . preg_replace('/\{[^}]+\}/', '{x}', $path);
            }
        }
        $routes = array_map(fn ($r) => preg_replace('/\{[^}]+\}/', '{x}', $r), $this->routes());
        sort($documented);
        sort($routes);

        $this->assertSame([], array_values(array_diff($documented, $routes)), 'documented but there is no such route');
        $this->assertSame([], array_values(array_diff($routes, $documented)), 'a route that is not in the Swagger docs');
    }

    public function test_the_spec_names_the_optimizer_and_has_no_cash_only_text(): void
    {
        $spec = $this->spec();

        $this->assertStringContainsString('Optimizer', $spec['info']['title']);
        $this->assertSame('https://rmb.testingenv.co.in/api/driver/v1', $spec['servers'][0]['url']);
        $this->assertStringNotContainsString('antfast.testingenv', json_encode($spec));
    }

    public function test_the_spec_route_puts_this_server_first(): void
    {
        config(['app.url' => 'https://example.test']);

        $json = $this->getJson('/api-docs/spec/driver')->assertOk()->json();

        $this->assertSame('https://example.test/api/driver/v1', $json['servers'][0]['url']);
        $this->assertSame('This server (APP_URL)', $json['servers'][0]['description']);
        $this->assertArrayHasKey('/auth/send-otp', $json['paths']);
    }

    public function test_the_console_opens_at_a_short_address_without_index_html(): void
    {
        $response = $this->get('/api-docs/driver')->assertOk();

        $this->assertStringContainsString('text/html', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('RMB Optimizer Driver API', $response->getFile()->getContent());
    }

    public function test_the_console_page_and_its_files_are_there(): void
    {
        foreach (['index.html', 'openapi.json', 'swagger-ui.css', 'swagger-ui-bundle.js', 'swagger-ui-standalone-preset.js'] as $file) {
            $this->assertFileExists(public_path('api/driver/swagger/' . $file));
        }
        $html = file_get_contents(public_path('api/driver/swagger/index.html'));
        $this->assertStringContainsString('/api/driver/swagger/swagger-ui-bundle.js', $html);
        $this->assertStringNotContainsString('/api/app/swagger/', $html);
    }
}

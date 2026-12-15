<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\DriverDevice;
use App\Models\DriverTransitMixer;
use App\Models\OtpRequest;
use App\Models\RefreshToken;
use App\Models\TransitMixer;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * The driver app API (/api/driver/v1): sign-in, profile, vehicles and devices. The answers must have the same fields as the
 * answers of the AntFast Cash order app (tests/fixtures/driver-api are its sample answers), so the same app works with both.
 * Runs on the local copy of the database inside a transaction that is rolled back.
 *   php artisan test tests/Feature/DriverApiSignInTest.php
 */
class DriverApiSignInTest extends TestCase
{
    use DatabaseTransactions;

    private Driver $driver;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $withTruck = DriverTransitMixer::where('status', 'Active')
            ->whereIn('transit_mixer_id', TransitMixer::where('status', 'Active')->pluck('id'))->pluck('driver_id');
        $this->driver = Driver::where('status', 'Active')->whereNotNull('user_id')->whereNotNull('phone')
            ->whereIn('id', $withTruck)->whereIn('user_id', User::where('status', 'Active')->pluck('id'))->first() ?? new Driver();
        $this->user = $this->driver->exists ? (User::find($this->driver->user_id) ?? new User()) : new User();
        if (! $this->driver->exists || ! $this->user->exists || $this->user->status !== 'Active') {
            $this->markTestSkipped('Needs an active driver with a login and a truck in the local database copy.');
        }
        // A clean start: no truck chosen, no code or token left over.
        $this->driver->forceFill(['active_vehicle_type' => null, 'active_vehicle_id' => null])->save();
        $this->user->tokens()->delete();
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path("tests/fixtures/driver-api/{$name}.json")), true);
    }

    /** The same fields as the sample (objects recursively; a list is compared by its first row; null / empty are open). */
    private function assertSameShape(array $sample, array $actual, string $path = ''): void
    {
        foreach ($sample as $key => $value) {
            $this->assertArrayHasKey($key, $actual, "missing {$path}{$key}");
            if (is_array($value) && $value !== [] && is_array($actual[$key]) && $actual[$key] !== []) {
                if (array_is_list($value)) {
                    $this->assertTrue(array_is_list($actual[$key]), "{$path}{$key} is not a list");
                    $first = $value[0];
                    if (is_array($first)) {
                        $this->assertSameShape($first, $actual[$key][0], "{$path}{$key}.");
                    }
                } else {
                    $this->assertSameShape($value, $actual[$key], "{$path}{$key}.");
                }
            }
        }
    }

    private function signIn(): array
    {
        $send = $this->postJson('/api/driver/v1/auth/send-otp', ['phone' => $this->driver->phone])->assertOk()->json();
        $verify = $this->postJson('/api/driver/v1/auth/verify-otp', [
            'verificationId' => $send['verificationId'],
            'otp'            => config('driver_app.test_otp'),
            'device'         => ['token' => 'test-fcm-token-' . $this->driver->id, 'platform' => 'android', 'name' => 'Pixel', 'appVersion' => '1.0.0'],
        ])->assertOk()->json();

        return [$send, $verify];
    }

    public function test_app_config_has_the_fields_of_the_cash_app_and_the_stages_of_the_optimizer(): void
    {
        $json = $this->getJson('/api/driver/v1/app/config?platform=android&version=0.9.0')->assertOk()->json();

        $this->assertSameShape($this->fixture('app-config'), $json);
        $this->assertTrue($json['update']['forceUpdate'] === false || $json['update']['forceUpdate'] === true);
        $this->assertSame(['loading', 'qc', 'travel', 'insp', 'pouring', 'cleaning', 'return'], array_column($json['stages']['truck'], 'key'));
        $this->assertSame(['qc', 'travel', 'insp', 'install', 'pouring', 'cleaning', 'return'], array_column($json['stages']['pump'], 'key'));
        $this->assertFalse($json['podRequired'], 'the Optimizer has no signature screen');
        $this->assertFalse($json['plantConfirms']);
    }

    public function test_the_code_is_sent_checked_and_gives_the_tokens_the_driver_the_vehicles_and_the_next_step(): void
    {
        [$send, $verify] = $this->signIn();

        $this->assertSameShape($this->fixture('send-otp'), $send);
        $this->assertSame(6, $send['otpLength']);
        $this->assertSameShape($this->fixture('verify-otp'), $verify);
        $this->assertSame('Bearer', $verify['tokenType']);
        $this->assertSame($this->driver->id, $verify['driver']['id']);
        $this->assertContains($verify['nextStep'], ['home', 'select_vehicle']);
        $this->assertTrue(DriverDevice::where('token', 'test-fcm-token-' . $this->driver->id)->where('driver_id', $this->driver->id)->exists());
    }

    public function test_an_unknown_number_and_a_wrong_code_answer_like_the_cash_app(): void
    {
        $unknown = $this->postJson('/api/driver/v1/auth/send-otp', ['phone' => '1112223334'])->assertStatus(404)->json();
        $this->assertSameShape($this->fixture('error-driver-not-found'), $unknown);

        $send = $this->postJson('/api/driver/v1/auth/send-otp', ['phone' => $this->driver->phone])->assertOk()->json();
        $wrong = $this->postJson('/api/driver/v1/auth/verify-otp', ['verificationId' => $send['verificationId'], 'otp' => '000000'])->assertStatus(422)->json();
        $this->assertSameShape($this->fixture('error-invalid-otp'), $wrong);
        $this->assertSame(4, $wrong['attemptsRemaining']);
    }

    public function test_the_number_is_found_in_every_form_the_app_may_send_it(): void
    {
        foreach (['+971' . $this->driver->phone, '00971' . $this->driver->phone, '0' . $this->driver->phone, $this->driver->phone] as $sent) {
            $this->postJson('/api/driver/v1/auth/send-otp', ['phone' => $sent])->assertOk();
        }
    }

    public function test_me_vehicles_select_and_devices_with_the_token(): void
    {
        [, $verify] = $this->signIn();
        $auth = ['Authorization' => 'Bearer ' . $verify['accessToken']];

        $me = $this->getJson('/api/driver/v1/me', $auth)->assertOk()->json();
        $this->assertSameShape($this->fixture('me'), $me);

        $vehicles = $this->getJson('/api/driver/v1/vehicles', $auth)->assertOk()->json();
        $this->assertSameShape($this->fixture('vehicles'), $vehicles);
        $truck = collect($vehicles['vehicles'])->firstWhere('type', 'truck');
        $this->assertNotNull($truck);

        $selected = $this->postJson('/api/driver/v1/vehicles/select', ['type' => 'truck', 'id' => $truck['id']], $auth)->assertOk()->json();
        $this->assertSameShape($this->fixture('vehicles-select'), $selected);
        $this->assertSame($truck['id'], $selected['driver']['activeVehicle']['id']);

        $this->postJson('/api/driver/v1/vehicles/select', ['type' => 'truck', 'id' => 99999999], $auth)->assertStatus(403)->assertJson(['code' => 'VEHICLE_NOT_ASSIGNED']);

        $this->postJson('/api/driver/v1/devices', ['token' => 'another-token', 'platform' => 'ios'], $auth)->assertOk()->assertExactJson($this->fixture('devices'));
        $this->postJson('/api/driver/v1/devices/remove', ['token' => 'another-token'], $auth)->assertOk();
        $this->assertFalse(DriverDevice::where('token', 'another-token')->exists());
    }

    public function test_without_a_token_the_api_answers_unauthorized(): void
    {
        $this->getJson('/api/driver/v1/me')->assertStatus(401);
        $this->getJson('/api/driver/v1/me', ['Authorization' => 'Bearer nonsense'])->assertStatus(401);
    }

    public function test_refresh_gives_new_tokens_and_the_old_refresh_token_stops_working_sign_out_ends_the_session(): void
    {
        [, $verify] = $this->signIn();

        $refreshed = $this->postJson('/api/driver/v1/auth/refresh', ['refreshToken' => $verify['refreshToken']])->assertOk()->json();
        $this->assertSameShape($this->fixture('refresh'), $refreshed);
        $this->assertNotSame($verify['accessToken'], $refreshed['accessToken']);

        $this->postJson('/api/driver/v1/auth/refresh', ['refreshToken' => $verify['refreshToken']])->assertStatus(401)->assertJson(['code' => 'SESSION_EXPIRED']);

        $auth = ['Authorization' => 'Bearer ' . $refreshed['accessToken']];
        $this->postJson('/api/driver/v1/auth/sign-out', ['refreshToken' => $refreshed['refreshToken']], $auth)->assertOk()->assertJson(['success' => true]);
        $this->assertTrue(RefreshToken::where('user_id', $this->user->id)->whereNull('revoked_at')->doesntExist());
    }

    public function test_the_code_is_locked_after_five_wrong_tries(): void
    {
        $send = $this->postJson('/api/driver/v1/auth/send-otp', ['phone' => $this->driver->phone])->assertOk()->json();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/driver/v1/auth/verify-otp', ['verificationId' => $send['verificationId'], 'otp' => '111111']);
        }
        $this->postJson('/api/driver/v1/auth/verify-otp', ['verificationId' => $send['verificationId'], 'otp' => config('driver_app.test_otp')])
            ->assertStatus(422)->assertJson(['code' => 'OTP_ATTEMPTS_EXCEEDED']);
        $this->assertNotNull(OtpRequest::where('verification_token', $send['verificationId'])->first()->locked_at);
    }
}

<?php

namespace App\Http\Controllers\DriverApi;

use App\Helpers\ConstantHelper;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverDevice;
use App\Models\OtpRequest;
use App\Models\RefreshToken;
use App\Models\User;
use App\Services\DriverApp\DriverAccount;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Driver sign-in. A code to the phone number the admin saved on the driver -- there is no password and no
 * self-registration: a number that is not a driver created on the Optimizer cannot sign in.
 *
 *   POST auth/send-otp     {phone, countryCode?}          -> verificationId
 *   POST auth/resend-otp   {verificationId}               -> a new verificationId
 *   POST auth/verify-otp   {verificationId, otp, device?} -> tokens, driver, vehicles, nextStep
 *   POST auth/refresh      {refreshToken}                 -> new tokens
 *   POST auth/sign-out     {refreshToken?, deviceToken?}  (signed in)
 */
class AuthController extends Controller
{
    use Concerns;

    private const OTP_TYPE = 'driver_sign_in';
    private const OTP_MAX_ATTEMPTS = 5;
    private const RESEND_AFTER_SECONDS = 30;
    private const MAX_RESENDS = 5;

    public function __construct(private DriverAccount $account) {}

    public function sendOtp(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, [
                'phone'       => ['required', 'string', 'max:20'],
                'countryCode' => ['nullable', 'string', 'max:6'],
            ], ['phone.required' => 'Enter your mobile number.']);

            $key = 'driver-otp:' . preg_replace('/\D/', '', $data['phone']);
            if (RateLimiter::tooManyAttempts($key, 5)) {
                return $this->error('TOO_MANY_REQUESTS',
                    'Too many codes requested. Try again in ' . ceil(RateLimiter::availableIn($key) / 60) . ' min.', 429);
            }
            RateLimiter::hit($key, 600);

            [$driver, $user] = $this->findDriver($data['phone'], $data['countryCode'] ?? null);

            if (! $driver || ! $user) {
                return $this->error('DRIVER_NOT_FOUND',
                    'This number is not registered as a driver. Contact RMB admin.', 404, ['fields' => ['phone' => 'Not a registered driver.']]);
            }
            if ($driver->status !== ConstantHelper::ACTIVE || $user->status !== ConstantHelper::ACTIVE) {
                return $this->error('ACCOUNT_INACTIVE', 'Your driver account is inactive. Contact RMB admin.', 403);
            }

            return response()->json($this->otpPayload($this->issueOtp($user, $driver)));
        });
    }

    public function resendOtp(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, ['verificationId' => ['required', 'string']]);

            $previous = OtpRequest::where('verification_token', $data['verificationId'])
                ->where('type', self::OTP_TYPE)->latest('id')->first();

            if (! $previous) {
                return $this->error('INVALID_VERIFICATION_SESSION', 'Your session has expired. Enter your number again.', 422);
            }
            $wait = self::RESEND_AFTER_SECONDS - (int) $previous->created_at->diffInSeconds(now(), true);
            if ($wait > 0) {
                return $this->error('RESEND_TOO_SOON', "Wait {$wait} seconds before asking for a new code.", 429,
                    ['resendAfterSeconds' => $wait]);
            }
            if ((int) $previous->resend_count >= self::MAX_RESENDS) {
                return $this->error('TOO_MANY_REQUESTS', 'Too many codes requested. Enter your number again later.', 429);
            }

            $user = User::find($previous->user_id);
            $driver = $user ? Driver::where('user_id', $user->id)->first() : null;
            if (! $user || ! $driver) {
                return $this->error('INVALID_VERIFICATION_SESSION', 'Your session has expired. Enter your number again.', 422);
            }

            return response()->json($this->otpPayload($this->issueOtp($user, $driver, $previous)));
        });
    }

    public function verifyOtp(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, [
                'verificationId'    => ['required', 'string'],
                'otp'               => ['required', 'digits:6'],
                'device'            => ['nullable', 'array'],
                'device.token'      => ['nullable', 'string', 'max:512'],
                'device.platform'   => ['nullable', 'in:android,ios'],
                'device.name'       => ['nullable', 'string', 'max:120'],
                'device.appVersion' => ['nullable', 'string', 'max:40'],
            ], ['otp.required' => 'Enter the 6-digit code.', 'otp.digits' => 'Enter the 6-digit code.']);

            $otp = OtpRequest::where('verification_token', $data['verificationId'])
                ->where('type', self::OTP_TYPE)->latest('id')->first();

            if (! $otp) {
                return $this->error('INVALID_VERIFICATION_SESSION', 'Your session has expired. Enter your number again.', 422);
            }
            if ($failure = $this->checkOtp($otp, $data['otp'])) {
                return $failure;
            }

            $user = User::findOrFail($otp->user_id);
            $driver = Driver::where('user_id', $user->id)->firstOrFail();
            if ($driver->status !== ConstantHelper::ACTIVE || $user->status !== ConstantHelper::ACTIVE) {
                return $this->error('ACCOUNT_INACTIVE', 'Your driver account is inactive. Contact RMB admin.', 403);
            }

            $otp->status = ConstantHelper::INACTIVE;
            $otp->save();

            // One phone session at a time: older driver app tokens stop working.
            $user->tokens()->where('name', 'driver-app')->delete();

            if (! empty($data['device']['token'])) {
                $this->registerDevice($driver, $user, $data['device']);
            }

            return response()->json($this->account->authPayload($user, $driver));
        });
    }

    public function refresh(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, ['refreshToken' => ['required', 'string']]);

            $token = RefreshToken::where('token', hash('sha256', $data['refreshToken']))->first();
            if (! $token || ! $token->isValid()) {
                return $this->error('SESSION_EXPIRED', 'Your session has expired. Sign in again.', 401);
            }

            $user = User::find($token->user_id);
            $driver = $user ? Driver::where('user_id', $user->id)->first() : null;

            if (! $user || ! $driver || ucfirst(strtolower((string) $user->user_type)) !== ConstantHelper::USER_TYPE_DRIVER) {
                $token->update(['revoked_at' => now()]);

                return $this->error('SESSION_EXPIRED', 'Your session has expired. Sign in again.', 401);
            }
            if ($driver->status !== ConstantHelper::ACTIVE || $user->status !== ConstantHelper::ACTIVE) {
                $token->update(['revoked_at' => now()]);

                return $this->error('ACCOUNT_INACTIVE', 'Your driver account is inactive. Contact RMB admin.', 403);
            }

            $token->update(['revoked_at' => now()]);
            // The access token being replaced is revoked now (access tokens do not expire on their own).
            $user->tokens()->where('name', 'driver-app')->delete();

            return response()->json($this->account->authPayload($user, $driver));
        });
    }

    public function signOut(Request $request)
    {
        $driver = $this->driver($request);

        if ($request->filled('refreshToken')) {
            RefreshToken::where('token', hash('sha256', (string) $request->input('refreshToken')))->update(['revoked_at' => now()]);
        }
        if ($request->filled('deviceToken')) {
            DriverDevice::where('token', $request->input('deviceToken'))->delete();
        }

        // Frees the truck for the next shift unless a trip is still running.
        $this->account->releaseVehicle($driver);
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(['success' => true]);
    }

    // -----------------------------------------------------------------

    /** @return array{0: ?Driver, 1: ?User} */
    private function findDriver(string $phone, ?string $countryCode): array
    {
        $candidates = PhoneNumber::candidates($phone, $countryCode);

        $driver = Driver::whereIn('phone', $candidates)->where('status', ConstantHelper::ACTIVE)->whereNotNull('user_id')->orderByDesc('id')->first()
            ?? Driver::whereIn('phone', $candidates)->orderByDesc('id')->first();

        if (! $driver) {
            $user = User::whereIn('mobile_no', $candidates)->where('user_type', ConstantHelper::USER_TYPE_DRIVER)->first();
            $driver = $user ? Driver::where('user_id', $user->id)->first() : null;
        }

        $user = $driver?->user_id ? User::find($driver->user_id) : null;

        return [$driver, $user];
    }

    private function issueOtp(User $user, Driver $driver, ?OtpRequest $previous = null): OtpRequest
    {
        OtpRequest::where('user_id', $user->id)->where('type', self::OTP_TYPE)
            ->where('status', ConstantHelper::ACTIVE)->update(['status' => ConstantHelper::INACTIVE]);

        // PLACEHOLDER: no SMS provider is wired up. Production gets a random code (only in the log until an SMS
        // provider is connected); other environments use the fixed test code so the app can be tested.
        $code = app()->environment('production')
            ? (string) random_int(100000, 999999)
            : (string) config('driver_app.test_otp', '123456');

        $otp = new OtpRequest();
        $otp->user_id = $user->id;
        $otp->mobile_no = $driver->phone;
        $otp->type = self::OTP_TYPE;
        $otp->channel = 'sms';
        $otp->otp = $code;
        $otp->verification_token = Str::random(48);
        $otp->resend_count = $previous ? $previous->resend_count + 1 : 0;
        $otp->attempt_count = 0;
        $otp->locked_at = null;
        $otp->status = ConstantHelper::ACTIVE;
        $otp->expired_at = now()->addMinutes(ConstantHelper::OTP_EXPIRY_TIME_IN_MINS);
        $otp->save();

        Log::info('[DRIVER-APP PLACEHOLDER] SMS OTP', [
            'phone' => $driver->phone,
            'otp'   => app()->environment('production') ? '******' : $code,
        ]);

        return $otp;
    }

    private function otpPayload(OtpRequest $otp): array
    {
        $digits = preg_replace('/\D/', '', (string) $otp->mobile_no);

        return [
            'verificationId'     => $otp->verification_token,
            'maskedPhone'        => strlen($digits) > 4 ? str_repeat('•', strlen($digits) - 4) . substr($digits, -4) : $digits,
            'expiresInSeconds'   => ConstantHelper::OTP_EXPIRY_TIME_IN_MINS * 60,
            'resendAfterSeconds' => self::RESEND_AFTER_SECONDS,
            'otpLength'          => 6,
        ];
    }

    private function checkOtp(OtpRequest $otp, string $submitted)
    {
        if ($otp->status !== ConstantHelper::ACTIVE || $otp->locked_at !== null) {
            return $this->error('OTP_ATTEMPTS_EXCEEDED', 'Too many incorrect codes. Request a new code.', 422);
        }
        if ($otp->expired_at->isPast()) {
            return $this->error('OTP_EXPIRED', 'This code has expired. Request a new code.', 422);
        }
        if (hash_equals((string) $otp->otp, $submitted)) {
            return null;
        }

        $attempts = (int) $otp->attempt_count + 1;
        $remaining = max(self::OTP_MAX_ATTEMPTS - $attempts, 0);
        $otp->attempt_count = $attempts;

        if ($remaining === 0) {
            $otp->locked_at = now();
            $otp->status = ConstantHelper::INACTIVE;
            $otp->save();

            return $this->error('OTP_ATTEMPTS_EXCEEDED', 'Too many incorrect codes. Request a new code.', 422);
        }
        $otp->save();

        return $this->error('INVALID_OTP', "That code is incorrect. {$remaining} attempt(s) left.", 422,
            ['fields' => ['otp' => 'Incorrect code.'], 'attemptsRemaining' => $remaining]);
    }

    private function registerDevice(Driver $driver, User $user, array $device): void
    {
        DriverDevice::updateOrCreate(['token' => $device['token']], [
            'driver_id'      => $driver->id,
            'user_id'        => $user->id,
            'platform'       => $device['platform'] ?? null,
            'device_name'    => $device['name'] ?? null,
            'app_version'    => $device['appVersion'] ?? null,
            'status'         => 'Active',
            'last_used_at'   => now(),
            'invalidated_at' => null,
        ]);
    }
}

<?php

namespace App\Http\Controllers\CustomerApi;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerDevice;
use App\Models\CustomerRefreshToken;
use App\Models\CustomerSignIn;
use App\Services\CustomerApp\CustomerAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Customer sign-in. A code to the mobile number saved on the customer record: there is no password and no self-registration,
 * a number that is not a customer of RMB cannot sign in. The same paths and fields as the Cash customer app.
 *
 *   POST auth/sign-in             {identifier|phone, countryCode?} -> verificationId  (the mobile number; `identifier` as in the Cash app)
 *   POST auth/sign-in/resend-otp  {verificationId}               -> a new verificationId
 *   POST auth/sign-in/verify-otp  {verificationId, otp, device?} -> tokens, user, access
 *   POST auth/refresh             {refreshToken}                 -> new tokens
 *   POST auth/sign-out            {refreshToken?, deviceToken?}  (signed in)
 */
class AuthController extends Controller
{
    use Concerns;

    public function __construct(private CustomerAccount $account) {}

    public function signIn(Request $request)
    {
        return $this->guard(function () use ($request) {
            // The Cash app sends `identifier`, the Optimizer also accepts `phone`: the mobile number either way.
            $request->merge(['phone' => $request->input('phone', $request->input('identifier'))]);
            $data = $this->check($request, ['phone' => ['required', 'string', 'max:20'], 'countryCode' => ['nullable', 'string', 'max:6']],
                ['phone.required' => 'Enter your mobile number.']);

            $key = 'customer-otp:' . preg_replace('/\D/', '', $data['phone']);
            if (RateLimiter::tooManyAttempts($key, 5)) {
                return $this->error('TOO_MANY_REQUESTS', 'Too many codes requested. Try again in ' . ceil(RateLimiter::availableIn($key) / 60) . ' min.', 429);
            }
            RateLimiter::hit($key, 600);

            $customer = $this->account->find($data['phone'], $data['countryCode'] ?? null);
            if (! $customer) {
                return $this->error('CUSTOMER_NOT_FOUND', 'This number is not registered with RMB. Contact RMB.', 404, ['fields' => ['phone' => 'Not a registered customer.']]);
            }
            if (! $this->account->isActive($customer)) {
                return $this->error('ACCOUNT_INACTIVE', 'Your account is inactive. Contact RMB.', 403);
            }

            return response()->json($this->account->otpPayload($this->account->issueOtp($customer)));
        });
    }

    public function resendOtp(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, ['verificationId' => ['required', 'string']]);

            $previous = CustomerSignIn::where('verification_token', $data['verificationId'])->latest('id')->first();
            if (! $previous) {
                return $this->error('INVALID_VERIFICATION_SESSION', 'Your session has expired. Enter your number again.', 422);
            }
            $wait = (int) config('customer_app.otp.resend_after_seconds', 30) - (int) $previous->created_at->diffInSeconds(now(), true);
            if ($wait > 0) {
                return $this->error('RESEND_TOO_SOON', "Wait {$wait} seconds before asking for a new code.", 429, ['resendAfterSeconds' => $wait]);
            }
            if ((int) $previous->resend_count >= (int) config('customer_app.otp.max_resends', 5)) {
                return $this->error('TOO_MANY_REQUESTS', 'Too many codes requested. Enter your number again later.', 429);
            }

            $customer = Customer::withoutGlobalScopes()->find($previous->customer_id);
            if (! $customer) {
                return $this->error('INVALID_VERIFICATION_SESSION', 'Your session has expired. Enter your number again.', 422);
            }

            return response()->json($this->account->otpPayload($this->account->issueOtp($customer, $previous)));
        });
    }

    public function verifyOtp(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, [
                'verificationId' => ['required', 'string'], 'otp' => ['required', 'digits:6'],
                'device' => ['nullable', 'array'], 'device.token' => ['nullable', 'string', 'max:512'], 'device.platform' => ['nullable', 'in:android,ios'],
                'device.name' => ['nullable', 'string', 'max:120'], 'device.appVersion' => ['nullable', 'string', 'max:40'],
            ], ['otp.required' => 'Enter the 6-digit code.', 'otp.digits' => 'Enter the 6-digit code.']);

            $otp = CustomerSignIn::where('verification_token', $data['verificationId'])->latest('id')->first();
            if (! $otp) {
                return $this->error('INVALID_VERIFICATION_SESSION', 'Your session has expired. Enter your number again.', 422);
            }
            if ($failure = $this->checkOtp($otp, $data['otp'])) {
                return $failure;
            }

            $customer = Customer::withoutGlobalScopes()->find($otp->customer_id);
            if (! $this->account->isActive($customer)) {
                return $this->error('ACCOUNT_INACTIVE', 'Your account is inactive. Contact RMB.', 403);
            }

            $otp->forceFill(['used_at' => now()])->save();
            if (! empty($data['device']['token'])) {
                $this->registerDevice($customer, $data['device']);
            }

            return response()->json($this->account->authPayload($customer));
        });
    }

    public function refresh(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, ['refreshToken' => ['required', 'string']]);

            $token = CustomerRefreshToken::where('token', hash('sha256', $data['refreshToken']))->first();
            if (! $token || ! $token->isValid()) {
                return $this->error('SESSION_EXPIRED', 'Your session has expired. Sign in again.', 401);
            }
            $customer = Customer::withoutGlobalScopes()->find($token->customer_id);
            if (! $customer) {
                $token->update(['revoked_at' => now()]);

                return $this->error('SESSION_EXPIRED', 'Your session has expired. Sign in again.', 401);
            }
            if (! $this->account->isActive($customer)) {
                $token->update(['revoked_at' => now()]);

                return $this->error('ACCOUNT_INACTIVE', 'Your account is inactive. Contact RMB.', 403);
            }

            $token->update(['revoked_at' => now()]);

            return response()->json($this->account->authPayload($customer));
        });
    }

    public function signOut(Request $request)
    {
        if ($request->filled('refreshToken')) {
            CustomerRefreshToken::where('token', hash('sha256', (string) $request->input('refreshToken')))->update(['revoked_at' => now()]);
        }
        if ($request->filled('deviceToken')) {
            CustomerDevice::where('token', $request->input('deviceToken'))->delete();
        }
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(['success' => true]);
    }

    // -----------------------------------------------------------------

    private function checkOtp(CustomerSignIn $otp, string $submitted)
    {
        if ($otp->used_at !== null || $otp->locked_at !== null) {
            return $this->error('OTP_ATTEMPTS_EXCEEDED', 'Too many incorrect codes. Request a new code.', 422);
        }
        if ($otp->expires_at->isPast()) {
            return $this->error('OTP_EXPIRED', 'This code has expired. Request a new code.', 422);
        }
        if (hash_equals((string) $otp->otp, $submitted)) {
            return null;
        }

        $attempts = (int) $otp->attempt_count + 1;
        $remaining = max((int) config('customer_app.otp.max_attempts', 5) - $attempts, 0);
        $otp->attempt_count = $attempts;
        if ($remaining === 0) {
            $otp->locked_at = now();
            $otp->save();

            return $this->error('OTP_ATTEMPTS_EXCEEDED', 'Too many incorrect codes. Request a new code.', 422);
        }
        $otp->save();

        return $this->error('INVALID_OTP', "That code is incorrect. {$remaining} attempt(s) left.", 422,
            ['fields' => ['otp' => 'Incorrect code.'], 'attemptsRemaining' => $remaining]);
    }

    private function registerDevice(Customer $customer, array $device): void
    {
        CustomerDevice::updateOrCreate(['token' => $device['token']], [
            'customer_id' => $customer->id, 'platform' => $device['platform'] ?? null, 'device_name' => $device['name'] ?? null,
            'app_version' => $device['appVersion'] ?? null, 'status' => 'Active', 'last_used_at' => now(), 'invalidated_at' => null,
        ]);
    }
}

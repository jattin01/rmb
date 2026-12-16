<?php

namespace App\Services\CustomerApp;

use App\Helpers\ConstantHelper;
use App\Models\Customer;
use App\Models\CustomerRefreshToken;
use App\Models\CustomerSignIn;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Customer identity and sign-in: who a mobile number is, the code sent to it, the tokens, and the profile the app shows.
 *
 * The JSON follows the AntFast Cash customer app (the same fields), with what the Optimizer does not have switched off:
 * no sign-up, KYC, payment or ordering (`access.can*` are false).
 */
class CustomerAccount
{
    /** The customer saved with this mobile number (an Active one first). */
    public function find(string $phone, ?string $countryCode = null): ?Customer
    {
        $numbers = PhoneNumber::candidates($phone, $countryCode);

        return Customer::withoutGlobalScopes()->whereIn('mobile_no', $numbers)
            ->orderByRaw("status = 'Active' DESC")->orderByDesc('id')->first();
    }

    public function issueOtp(Customer $customer, ?CustomerSignIn $previous = null): CustomerSignIn
    {
        CustomerSignIn::where('customer_id', $customer->id)->whereNull('used_at')->whereNull('locked_at')->update(['used_at' => now()]);

        // PLACEHOLDER: no SMS provider is wired up. Production gets a random code (only in the log until an SMS provider is
        // connected); other environments use the fixed test code so the app can be tested.
        $code = app()->environment('production') ? (string) random_int(100000, 999999) : (string) config('customer_app.test_otp', '123456');

        $otp = CustomerSignIn::create([
            'customer_id' => $customer->id, 'mobile_no' => $customer->mobile_no, 'otp' => $code, 'verification_token' => Str::random(48),
            'resend_count' => $previous ? $previous->resend_count + 1 : 0, 'attempt_count' => 0,
            'expires_at' => now()->addMinutes((int) config('customer_app.otp.minutes_valid', 10)),
        ]);

        Log::info('[CUSTOMER-APP PLACEHOLDER] SMS OTP', ['phone' => $customer->mobile_no, 'otp' => app()->environment('production') ? '******' : $code]);

        return $otp;
    }

    public function otpPayload(CustomerSignIn $otp): array
    {
        $digits = preg_replace('/\D/', '', (string) $otp->mobile_no);

        return [
            'verificationId' => $otp->verification_token,
            'maskedContact'  => strlen($digits) > 4 ? str_repeat('•', strlen($digits) - 4) . substr($digits, -4) : $digits,
            'channel'        => 'sms',
            'expiresAt'      => $otp->expires_at->format('Y-m-d\TH:i:sP'),
            'maxAttempts'    => (int) config('customer_app.otp.max_attempts', 5),
            'resendAfterSeconds' => (int) config('customer_app.otp.resend_after_seconds', 30),
            'nextAction'     => ['type' => 'verify_otp'],
        ];
    }

    /** Sign-in / refresh response: new tokens and the customer. Older app tokens of the customer stop working. */
    public function authPayload(Customer $customer): array
    {
        $customer->tokens()->where('name', 'customer-app')->delete();

        return [
            'user'         => $this->userPayload($customer),
            'accessToken'  => $customer->createToken('customer-app', ['customer-app'])->plainTextToken,
            'refreshToken' => $this->issueRefreshToken($customer),
            'tokenType'    => 'Bearer',
            'nextStep'     => 'home',
            'kyc'          => 'not_required',
            'accountState' => 'active',
            'access'       => $this->accessPayload(),
        ];
    }

    public function userPayload(Customer $customer): array
    {
        return [
            'id'             => (string) $customer->id,
            'name'           => trim((string) ($customer->contact_person ?: $customer->name)),
            'email'          => $customer->email_id,
            'phone'          => $customer->mobile_no,
            'company'        => trim((string) $customer->name),
            'is_kyc_verified' => true,
            'accountType'    => 'business',
            'kycStatus'      => 'not_required',
            'avatarUrl'      => null,
            'countryCode'    => null,
        ];
    }

    /** What the signed-in customer may do: look at his orders, nothing else (ordering goes through the ERP). */
    public function accessPayload(): array
    {
        return [
            'userType' => 'user', 'state' => 'active', 'canUseApp' => true,
            'canCreateDraftOrders' => false, 'canSubmitOrders' => false, 'canMakePayments' => false,
            'blockedReason' => null, 'blockedMessage' => null, 'nextStep' => 'home',
        ];
    }

    private function issueRefreshToken(Customer $customer): string
    {
        CustomerRefreshToken::where('customer_id', $customer->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);

        $token = Str::random(80);
        CustomerRefreshToken::create(['customer_id' => $customer->id, 'token' => hash('sha256', $token), 'expires_at' => now()->addDays(30)]);

        return $token;
    }

    public function isActive(?Customer $customer): bool
    {
        return $customer && $customer->status === ConstantHelper::ACTIVE;
    }
}

<?php

namespace App\Services\CustomerApp;

use App\Models\CustomerDevice;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;

/**
 * Push notifications of the customer app (Firebase Cloud Messaging), to the phones the customer signed in on (customer_devices).
 *
 * It uses its own Firebase project ("customer" in config/firebase.php, key in FIREBASE_CUSTOMER_CREDENTIALS). While no key is set
 * nothing is sent and nothing fails: the notification stays in the list of the app. A token Firebase says is not valid any
 * more is switched off, so it is not tried again.
 */
class CustomerPush
{
    /** @param \Closure|null $messaging builds the Firebase messaging client (a test gives its own) */
    public function __construct(private ?\Closure $messaging = null) {}

    /** Whether a key is set, so a push can be sent at all. */
    public static function configured(): bool
    {
        $path = (string) config('firebase.projects.customer.credentials');

        return $path !== '' && is_file(str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) ? $path : base_path($path));
    }

    /**
     * @param  array<string, scalar|null>  $data  what the app reads when the push is tapped (the order, the category)
     * @return int how many phones Firebase accepted
     */
    public function send(int $customerId, string $title, string $body, array $data = []): int
    {
        $tokens = CustomerDevice::where('customer_id', $customerId)->where('status', 'Active')->whereNull('invalidated_at')->pluck('token')->all();
        if (! $tokens) {
            return 0;
        }
        if (! $this->messaging && ! self::configured()) {
            return 0;
        }

        try {
            $client = $this->messaging ? ($this->messaging)() : \Kreait\Laravel\Firebase\Facades\Firebase::project('customer')->messaging();
            $message = CloudMessage::new()
                ->withNotification(Notification::create($title, mb_substr($body, 0, 240)))
                ->withData(array_map(fn ($v) => (string) $v, array_filter($data, fn ($v) => $v !== null)));
            $report = $client->sendMulticast($message, $tokens);
        } catch (\Throwable $e) {
            Log::warning('[CUSTOMER-APP] push not sent: ' . $e->getMessage());

            return 0;
        }

        $dead = array_merge($report->invalidTokens(), $report->unknownTokens());
        if ($dead) {
            CustomerDevice::whereIn('token', $dead)->update(['status' => 'Invalid', 'invalidated_at' => now()]);
        }

        return count($report->validTokens());
    }
}

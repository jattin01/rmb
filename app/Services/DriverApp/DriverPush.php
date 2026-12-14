<?php

namespace App\Services\DriverApp;

use App\Models\DriverDevice;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;

/**
 * Push notifications of the driver app (Firebase Cloud Messaging), to the phones the driver signed in on (driver_devices).
 *
 * It uses its own Firebase project ("driver" in config/firebase.php, key in FIREBASE_DRIVER_CREDENTIALS). While no key is set
 * nothing is sent and nothing fails: the notification stays in the list of the app. A token Firebase says is not valid any
 * more is switched off, so it is not tried again.
 */
class DriverPush
{
    /** @param \Closure|null $messaging builds the Firebase messaging client (a test gives its own) */
    public function __construct(private ?\Closure $messaging = null) {}

    /** Whether a key is set, so a push can be sent at all. */
    public static function configured(): bool
    {
        $path = (string) config('firebase.projects.driver.credentials');

        return $path !== '' && is_file(str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) ? $path : base_path($path));
    }

    /**
     * @param  array<string, scalar|null>  $data  what the app reads when the push is tapped (the trip, the category)
     * @return int how many phones Firebase accepted
     */
    public function send(int $driverId, string $title, string $body, array $data = []): int
    {
        $tokens = DriverDevice::where('driver_id', $driverId)->where('status', 'Active')->whereNull('invalidated_at')->pluck('token')->all();
        if (! $tokens) {
            return 0;
        }
        if (! $this->messaging && ! self::configured()) {
            return 0;
        }

        try {
            $client = $this->messaging ? ($this->messaging)() : \Kreait\Laravel\Firebase\Facades\Firebase::project('driver')->messaging();
            $message = CloudMessage::new()
                ->withNotification(Notification::create($title, mb_substr($body, 0, 240)))
                ->withData(array_map(fn ($v) => (string) $v, array_filter($data, fn ($v) => $v !== null)));
            $report = $client->sendMulticast($message, $tokens);
        } catch (\Throwable $e) {
            Log::warning('[DRIVER-APP] push not sent: ' . $e->getMessage());

            return 0;
        }

        $dead = array_merge($report->invalidTokens(), $report->unknownTokens());
        if ($dead) {
            DriverDevice::whereIn('token', $dead)->update(['status' => 'Invalid', 'invalidated_at' => now()]);
        }

        return count($report->validTokens());
    }
}

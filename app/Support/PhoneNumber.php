<?php

namespace App\Support;

/** Phone numbers of the apps: the same number can be sent as +971501234567, 00971501234567, 0501234567 or 501234567. */
class PhoneNumber
{
    /**
     * Every form the number may be saved in, for a lookup.
     *
     * @return string[]
     */
    public static function candidates(string $phone, ?string $countryCode = null): array
    {
        $digits = preg_replace('/\D/', '', $phone);
        $digits = preg_replace('/^00/', '', $digits);
        $code = preg_replace('/\D/', '', (string) $countryCode);
        $out = [trim($phone), $digits];

        // Without the country code (the code sent with it, or the common ones).
        foreach (array_filter(array_unique(array_merge([$code], ['971', '91', '966', '92']))) as $c) {
            if (str_starts_with($digits, $c) && strlen($digits) > strlen($c) + 6) {
                $out[] = substr($digits, strlen($c));
            }
        }
        // Without the leading zero, and with it.
        foreach ($out as $n) {
            $n = ltrim((string) $n, '+');
            $out[] = ltrim($n, '0');
            $out[] = '0' . ltrim($n, '0');
        }

        return array_values(array_unique(array_filter($out, fn ($n) => $n !== '' && $n !== '0')));
    }
}

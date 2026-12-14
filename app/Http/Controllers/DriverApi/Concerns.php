<?php

namespace App\Http\Controllers\DriverApi;

use App\Helpers\ScheduleClock;
use App\Models\Driver;
use App\Services\DriverApp\DriverAppException;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;

/**
 * Shared bits for the driver app controllers. The error shape is {code, message, fields?}.
 */
trait Concerns
{
    protected function driver(Request $request): Driver
    {
        return $request->attributes->get('driver');
    }

    protected function error(string $code, string $message, int $status = 422, array $extra = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message] + $extra, $status);
    }

    /**
     * Validate or throw VALIDATION_ERROR with the first message per field.
     *
     * @throws DriverAppException
     */
    protected function check(Request $request, array $rules, array $messages = []): array
    {
        $validator = Validator::make($request->all(), $rules, $messages);

        if ($validator->fails()) {
            $fields = [];
            foreach ($validator->errors()->messages() as $field => $list) {
                $fields[$field] = $list[0];
            }
            throw new DriverAppException('VALIDATION_ERROR', reset($fields) ?: 'Check the highlighted fields.', 422, $fields);
        }

        return $validator->validated();
    }

    /** Run $fn and turn a DriverAppException into its JSON response. */
    protected function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (DriverAppException $e) {
            return $e->toResponse();
        }
    }

    /**
     * The time an action happened. The app sends `at` for actions queued while offline; it is used when it is in the
     * past (up to driver_app.offline_max_age_minutes), otherwise the server time is. Company clock, like the schedule.
     */
    protected function actionTime(Request $request): Carbon
    {
        $now = ScheduleClock::now();
        $sent = $request->input('at');

        if (! $sent) {
            return $now;
        }

        try {
            // A time with no offset is the schedule timezone's wall time (as every time of the API); one with an offset is converted.
            $at = Carbon::parse($sent, ScheduleClock::timezone())->setTimezone(ScheduleClock::timezone());
            $at = Carbon::parse($at->format('Y-m-d H:i:s'));
        } catch (\Throwable) {
            return $now;
        }

        $maxAge = (int) config('driver_app.offline_max_age_minutes', 720);
        if ($at->gt($now) || $at->lt($now->copy()->subMinutes($maxAge))) {
            return $now;
        }

        return $at;
    }

    protected function storeImage(UploadedFile $file, string $folder): string
    {
        return $file->store('driver-app/' . $folder . '/' . now()->format('Y/m'), config('driver_app.disk'));
    }
}

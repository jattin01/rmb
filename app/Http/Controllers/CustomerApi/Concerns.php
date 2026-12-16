<?php

namespace App\Http\Controllers\CustomerApi;

use App\Models\Customer;
use App\Services\CustomerApp\CustomerAppException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Shared bits for the customer app controllers. The error shape is {code, message, fields?}, the same as the driver app.
 */
trait Concerns
{
    protected function customer(Request $request): Customer
    {
        return $request->attributes->get('customer');
    }

    protected function error(string $code, string $message, int $status = 422, array $extra = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message] + $extra, $status);
    }

    /**
     * Validate or throw VALIDATION_ERROR with the first message per field.
     *
     * @throws CustomerAppException
     */
    protected function check(Request $request, array $rules, array $messages = []): array
    {
        $validator = Validator::make($request->all(), $rules, $messages);

        if ($validator->fails()) {
            $fields = [];
            foreach ($validator->errors()->messages() as $field => $list) {
                $fields[$field] = $list[0];
            }
            throw new CustomerAppException('VALIDATION_ERROR', reset($fields) ?: 'Check the highlighted fields.', 422, $fields);
        }

        return $validator->validated();
    }

    /** Run $fn and turn a CustomerAppException into its JSON response. */
    protected function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (CustomerAppException $e) {
            return $e->toResponse();
        }
    }
}

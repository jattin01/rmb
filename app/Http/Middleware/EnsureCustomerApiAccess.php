<?php

namespace App\Http\Middleware;

use App\Helpers\ConstantHelper;
use App\Models\Customer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Customer app (/api/customer/v1) access:
 *
 *   - the bearer token must be a customer app token (the customer himself, not a staff user);
 *   - the customer must be Active;
 *   - the Customer row is put on the request as the `customer` attribute.
 */
class EnsureCustomerApiAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $customer = $request->user();

        if (! $customer instanceof Customer || ! $customer->tokenCan('customer-app')) {
            return response()->json(['code' => 'UNAUTHORIZED', 'message' => 'Sign in to continue.'], 401);
        }
        if ($customer->status !== ConstantHelper::ACTIVE) {
            return response()->json(['code' => 'ACCOUNT_INACTIVE', 'message' => 'Your account is inactive. Contact RMB.'], 403);
        }

        $request->attributes->set('customer', $customer);

        return $next($request);
    }
}

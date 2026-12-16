<?php

namespace App\Http\Controllers\CustomerApi;

use App\Http\Controllers\Controller;
use App\Models\CustomerNotification;
use App\Services\CustomerApp\CustomerAccount;
use App\Services\CustomerApp\CustomerOrders;
use Illuminate\Http\Request;

/**
 *   GET app/config   public: versions, support phone, the words of the stages and of the order states
 *   GET me           the signed-in customer
 *   GET home         his name, his company and the orders that are scheduled or on their way
 */
class ProfileController extends Controller
{
    use Concerns;

    public function __construct(private CustomerAccount $account, private CustomerOrders $orders) {}

    public function appConfig()
    {
        $stages = [];
        foreach ((array) config('customer_app.stages') as $type => $labels) {
            foreach ($labels as $key => $label) {
                $stages[$type][] = ['key' => $key, 'label' => $label];
            }
        }

        return response()->json([
            'versions'     => config('customer_app.versions'),
            'supportPhone' => config('customer_app.support_phone'),
            'stages'       => $stages,
            'orderStatus'  => config('customer_app.order_status'),
            'tabs'         => ['today', 'upcoming', 'active', 'completed', 'cancelled', 'all'],
            // The app polls the tracking screen this often while a truck is on its way.
            'trackingIntervalSeconds' => 15,
            // Orders are placed through RMB (ERP), not in the app.
            'canPlaceOrders' => false,
        ]);
    }

    public function me(Request $request)
    {
        $customer = $this->customer($request);

        return response()->json($this->account->userPayload($customer) + ['hasEmail' => (bool) $customer->email_id, 'accountType' => 'business',
            'kyc' => 'not_required', 'isKycVerified' => true, 'access' => $this->account->accessPayload()]);
    }

    public function home(Request $request)
    {
        $customer = $this->customer($request);
        $user = $this->account->userPayload($customer);

        return response()->json([
            'userName'            => $user['name'],
            'companyName'         => $user['company'],
            'activeOrders'        => $this->orders->active($customer),
            'unreadNotifications' => CustomerNotification::where('customer_id', $customer->id)->whereNull('read_at')->count(),
        ]);
    }
}

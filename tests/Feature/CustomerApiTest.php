<?php

namespace Tests\Feature;

use App\Helpers\ScheduleClock;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\Driver;
use App\Models\LiveOrder;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripQcReading;
use App\Models\User;
use App\Services\CustomerApp\CustomerNotifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * The customer app API (/api/customer/v1): sign-in with the mobile number of a customer, his orders, tracking, quality check
 * and notifications. Runs on the local copy of the database inside a transaction that is rolled back.
 *   php artisan test tests/Feature/CustomerApiTest.php
 */
class CustomerApiTest extends TestCase
{
    use DatabaseTransactions;

    private const PHONE = '5001234500';

    private Customer $customer;
    private LiveOrder $order;
    private LiveOrder $otherOrder;
    /** @var LiveOrderSchedule[] */
    private array $trips = [];
    private array $auth;

    protected function setUp(): void
    {
        parent::setUp();
        $orders = LiveOrder::whereNotNull('customer_id')->whereNull('deleted_at')->where('status', 'Active')
            ->whereIn('id', LiveOrderSchedule::where('status', 'Active')->select('order_id'))->orderByDesc('id')->get();
        $mine = $orders->first();
        $other = $mine ? $orders->first(fn ($o) => $o->customer_id !== $mine->customer_id) : null;
        if (! $mine || ! $other) {
            $this->markTestSkipped('Needs live orders of two customers with trips in the local database copy.');
        }
        [$this->order, $this->otherOrder] = [$mine, $other];
        $this->customer = Customer::withoutGlobalScopes()->findOrFail($mine->customer_id);
        $this->customer->forceFill(['mobile_no' => self::PHONE, 'status' => 'Active'])->save();
        $this->trips = LiveOrderSchedule::where('order_id', $mine->id)->where('status', 'Active')->orderBy('trip')->get()->all();

        // Nothing has started: the order is scheduled.
        foreach ($this->trips as $t) {
            $cols = [];
            foreach (['loading', 'qc', 'travel', 'insp', 'pouring', 'cleaning', 'return'] as $s) {
                $cols["actual_{$s}_start"] = $cols["actual_{$s}_end"] = $cols["actual_{$s}_time"] = null;
            }
            LiveOrderSchedule::whereKey($t->id)->update($cols);
        }
        CustomerNotification::where('customer_id', $this->customer->id)->delete();
        $this->auth = $this->signIn();
    }

    private function signIn(): array
    {
        $sent = $this->postJson('/api/customer/v1/auth/sign-in', ['phone' => self::PHONE])->assertOk()->json();
        $r = $this->postJson('/api/customer/v1/auth/sign-in/verify-otp', ['verificationId' => $sent['verificationId'], 'otp' => '123456'])->assertOk()->json();

        return ['Authorization' => 'Bearer ' . $r['accessToken'], '_refresh' => $r['refreshToken']];
    }

    private function headers(): array
    {
        return ['Authorization' => $this->auth['Authorization']];
    }

    private function url(string $path): string
    {
        return '/api/customer/v1/' . $path;
    }

    /** A trip of the order that is on its way to the site. */
    private function startTrip(int $i = 0): LiveOrderSchedule
    {
        $now = ScheduleClock::now()->startOfMinute();
        $cols = [];
        foreach (['loading', 'qc'] as $s) {
            $cols["actual_{$s}_start"] = $now->copy()->subMinutes(30);
            $cols["actual_{$s}_end"] = $now->copy()->subMinutes(20);
            $cols["actual_{$s}_time"] = 10;
        }
        $cols['actual_travel_start'] = $now->copy()->subMinutes(10);
        LiveOrderSchedule::whereKey($this->trips[$i]->id)->update($cols);

        return LiveOrderSchedule::find($this->trips[$i]->id);
    }

    // ------------------------------------------------------------------ sign-in

    public function test_a_number_that_is_not_a_customer_cannot_sign_in(): void
    {
        $this->postJson($this->url('auth/sign-in'), ['phone' => '5009999999'])->assertStatus(404)->assertJsonPath('code', 'CUSTOMER_NOT_FOUND');
        $this->postJson($this->url('auth/sign-in'), [])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR');
        // The Cash app's field name works too.
        $this->postJson($this->url('auth/sign-in'), ['identifier' => self::PHONE])->assertOk()->assertJsonStructure(['verificationId']);
    }

    public function test_the_code_is_checked_and_the_answer_has_the_fields_of_the_cash_app(): void
    {
        $sent = $this->postJson($this->url('auth/sign-in'), ['phone' => self::PHONE])->assertOk()->json();
        foreach (['verificationId', 'maskedContact', 'channel', 'expiresAt', 'maxAttempts', 'nextAction'] as $key) {
            $this->assertArrayHasKey($key, $sent);
        }
        $this->postJson($this->url('auth/sign-in/verify-otp'), ['verificationId' => $sent['verificationId'], 'otp' => '000000'])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_OTP');

        $ok = $this->postJson($this->url('auth/sign-in/verify-otp'), ['verificationId' => $sent['verificationId'], 'otp' => '123456'])->assertOk()->json();
        foreach (['user', 'accessToken', 'refreshToken', 'nextStep', 'access'] as $key) {
            $this->assertArrayHasKey($key, $ok);
        }
        $this->assertSame((string) $this->customer->id, $ok['user']['id']);
        $this->assertSame('home', $ok['nextStep']);
        $this->assertFalse($ok['access']['canSubmitOrders'], 'orders go through the ERP, not the app');
        $this->assertFalse($ok['access']['canMakePayments']);
    }

    public function test_the_calls_need_a_customer_token_and_a_staff_or_driver_token_is_refused(): void
    {
        $this->getJson($this->url('me'))->assertStatus(401);

        $driverUser = User::find(Driver::whereNotNull('user_id')->value('user_id'));
        if ($driverUser) {
            $token = $driverUser->createToken('driver-app', ['driver-app'])->plainTextToken;
            $this->app['auth']->forgetGuards();
            $this->getJson($this->url('me'), ['Authorization' => 'Bearer ' . $token])->assertStatus(401)->assertJsonPath('code', 'UNAUTHORIZED');
        }
    }

    public function test_the_refresh_token_gives_new_tokens_once(): void
    {
        $refresh = $this->auth['_refresh'];
        $new = $this->postJson($this->url('auth/refresh'), ['refreshToken' => $refresh])->assertOk()->json();
        $this->assertNotSame($refresh, $new['refreshToken']);
        $this->postJson($this->url('auth/refresh'), ['refreshToken' => $refresh])->assertStatus(401)->assertJsonPath('code', 'SESSION_EXPIRED');
    }

    public function test_an_inactive_customer_cannot_sign_in(): void
    {
        $this->customer->forceFill(['status' => 'Inactive'])->save();
        $this->postJson($this->url('auth/sign-in'), ['phone' => self::PHONE])->assertStatus(403)->assertJsonPath('code', 'ACCOUNT_INACTIVE');
    }

    // ------------------------------------------------------------------ profile and orders

    public function test_me_home_and_the_app_config(): void
    {
        $me = $this->getJson($this->url('me'), $this->headers())->assertOk()->json();
        $this->assertSame(self::PHONE, $me['phone']);
        $this->assertSame(trim($this->customer->name), $me['company']);

        $home = $this->getJson($this->url('home'), $this->headers())->assertOk()->json();
        foreach (['userName', 'companyName', 'activeOrders'] as $key) {
            $this->assertArrayHasKey($key, $home);
        }

        $config = $this->getJson($this->url('app/config'))->assertOk()->json();
        $this->assertFalse($config['canPlaceOrders']);
        $this->assertSame('Being loaded at the plant', collect($config['stages']['truck'])->firstWhere('key', 'loading')['label']);
    }

    public function test_the_customer_sees_his_orders_only(): void
    {
        $list = $this->getJson($this->url('orders?status=all&pageSize=50'), $this->headers())->assertOk()->json();
        $ids = array_column($list['items'], 'orderId');
        $this->assertContains((string) $this->order->id, $ids);
        $this->assertNotContains((string) $this->otherOrder->id, $ids);
        foreach (['orderId', 'orderNo', 'status', 'statusLabel', 'grade', 'location', 'timeSlot', 'volume', 'date', 'delivered', 'total'] as $key) {
            $this->assertArrayHasKey($key, $list['items'][0]);
        }

        // Another customer's order is "not found", whatever the screen.
        foreach (['', '/tracking', '/operations', '/quality-check'] as $tail) {
            $this->getJson($this->url('orders/' . $this->otherOrder->id . $tail), $this->headers())->assertStatus(404)->assertJsonPath('code', 'ORDER_NOT_FOUND');
        }
    }

    public function test_order_details_have_the_forecast_and_the_stages_of_every_trip(): void
    {
        $d = $this->getJson($this->url('orders/' . $this->order->id), $this->headers())->assertOk()->json();

        $this->assertSame((string) $this->order->id, $d['orderId']);
        $this->assertSame('scheduled', $d['status']);
        $this->assertSame('Scheduled', $d['statusLabel']);
        $this->assertSame($this->order->project, $d['project']['name']);
        $this->assertSame('not_started', $d['forecast']['status']);
        $this->assertCount(count($this->trips), array_filter($d['stages'], fn ($s) => $s['type'] === 'truck'));
        $stages = collect($d['stages'])->firstWhere('type', 'truck')['stages'];
        $this->assertSame(['loading', 'qc', 'travel', 'insp', 'pouring', 'cleaning', 'return'], array_column($stages, 'key'));
        $this->assertSame('pending', $stages[0]['state']);
    }

    public function test_the_pump_job_of_the_order_is_first_in_the_details_and_the_trucks_follow(): void
    {
        $source = \App\Models\LiveOrderPumpSchedule::latest('id')->first();
        if (! $source) {
            $this->markTestSkipped('Needs a pump job in the local database copy.');
        }
        \App\Models\LiveOrderPumpSchedule::where('order_id', $this->order->id)->update(['status' => 'Inactive']);
        $job = $source->replicate();
        $job->forceFill(['order_id' => $this->order->id, 'status' => 'Active', 'trip' => 1, 'pump' => 'TEST-PUMP-X'])->save();

        $d = $this->getJson($this->url('orders/' . $this->order->id), $this->headers())->assertOk()->json();

        $types = array_column($d['stages'], 'type');
        $this->assertSame(array_merge(['pump'], array_fill(0, count($this->trips), 'truck')), $types, 'the pump first, then the trucks');
        $pump = $d['stages'][0];
        $this->assertSame('TEST-PUMP-X', $pump['vehicle']['number']);
        $this->assertSame(['qc', 'travel', 'insp', 'install', 'pouring', 'cleaning', 'return'], array_column($pump['stages'], 'key'));
        $this->assertNull($pump['quantityM3']);

        // An inactive pump job is not shown.
        \App\Models\LiveOrderPumpSchedule::whereKey($job->id)->update(['status' => 'Inactive']);
        $again = $this->getJson($this->url('orders/' . $this->order->id), $this->headers())->assertOk()->json();
        $this->assertNotContains('pump', array_column($again['stages'], 'type'));
    }

    public function test_the_tabs_follow_the_state_of_the_order(): void
    {
        // An order of today (an order of a past day that never started is not active).
        LiveOrder::whereKey($this->order->id)->update(['delivery_date' => ScheduleClock::now()->format('Y-m-d H:i:s')]);
        $active = $this->getJson($this->url('orders?status=active&pageSize=50'), $this->headers())->assertOk()->json('items');
        $this->assertContains((string) $this->order->id, array_column($active, 'orderId'), 'a scheduled order is active');

        $this->startTrip();
        $card = collect($this->getJson($this->url('orders?status=active&pageSize=50'), $this->headers())->json('items'))->firstWhere('orderId', (string) $this->order->id);
        $this->assertSame('delivering', $card['status']);

        $this->getJson($this->url('orders?status=bogus'), $this->headers())->assertStatus(422);
    }

    public function test_an_old_order_that_never_started_is_not_active(): void
    {
        LiveOrder::whereKey($this->order->id)->update(['delivery_date' => ScheduleClock::now()->subDays(5)->format('Y-m-d H:i:s')]);
        $ids = fn (string $tab) => array_column($this->getJson($this->url('orders?status=' . $tab . '&pageSize=50'), $this->headers())->json('items'), 'orderId');

        $this->assertNotContains((string) $this->order->id, $ids('active'));
        $this->assertContains((string) $this->order->id, $ids('all'), 'it is still in his history');
        $this->assertNotContains((string) $this->order->id, array_column($this->getJson($this->url('home'), $this->headers())->json('activeOrders'), 'orderId'));
    }

    // ------------------------------------------------------------------ tracking

    public function test_tracking_has_the_stage_the_arrival_and_never_the_driver(): void
    {
        $trip = $this->startTrip();
        $t = $this->getJson($this->url('orders/' . $this->order->id . '/tracking'), $this->headers())->assertOk()->json();

        foreach (['orderId', 'deliveryStatus', 'truckVisible', 'currentStage', 'estimatedArrival', 'trips', 'trucks', 'pumps', 'forecast', 'tracking', 'destination'] as $key) {
            $this->assertArrayHasKey($key, $t);
        }
        $this->assertSame('In Progress', $t['deliveryStatus']);
        $this->assertSame('travel', $t['currentStage']['code']);
        $this->assertSame('On the way to your site', $t['currentStage']['label']);
        $this->assertSame(count($this->trips), $t['trips']['total']);
        $this->assertSame(1, $t['trips']['active']);
        $this->assertNotNull($t['estimatedArrival']);
        $this->assertNull($t['driver']);
        $this->assertSame((string) $trip->transit_mixer, $t['trucks'][0]['vehicle']['number']);
        $this->assertSame('travel', $t['trucks'][0]['stage']['code']);

        // The driver's name and phone are nowhere in the answer.
        $driver = $trip->driver_id ? Driver::find($trip->driver_id) : null;
        if ($driver) {
            $body = json_encode($t);
            $this->assertStringNotContainsString((string) $driver->phone, $body);
            if (trim((string) $driver->name) !== '') {
                $this->assertStringNotContainsString(trim((string) $driver->name), $body);
            }
        }
    }

    public function test_the_arrival_moves_with_the_delay_and_is_exact_once_the_truck_is_there(): void
    {
        $trip = $this->startTrip();
        $planned = $trip->planned_travel_end;
        $before = $this->getJson($this->url('orders/' . $this->order->id . '/tracking'), $this->headers())->json('trucks.0');
        $this->assertTrue($before['isEstimated']);

        $arrived = ScheduleClock::now()->startOfMinute()->subMinutes(2);
        LiveOrderSchedule::whereKey($trip->id)->update(['actual_travel_end' => $arrived, 'actual_travel_time' => 8, 'actual_insp_start' => $arrived->copy()->addMinute()]);
        $after = $this->getJson($this->url('orders/' . $this->order->id . '/tracking'), $this->headers())->json('trucks.0');
        $this->assertFalse($after['isEstimated']);
        $this->assertSame($arrived->format('Y-m-d\TH:i:s'), $after['estimatedArrival']);
        $this->assertSame('insp', $after['stage']['code']);
        $this->assertNotNull($planned);
    }

    public function test_operations_lists_the_trucks_and_the_technician(): void
    {
        LiveOrder::whereKey($this->order->id)->update(['qc_technician_id' => Driver::value('id')]);
        $o = $this->getJson($this->url('orders/' . $this->order->id . '/operations'), $this->headers())->assertOk()->json();

        $types = array_column($o['resources'], 'type');
        $this->assertContains('truck', $types);
        $this->assertContains('technician', $types);
        $this->assertSame('Not at site yet', $o['siteProgress']['checkpoint']);
    }

    public function test_the_quality_check_shows_what_the_technician_recorded(): void
    {
        $empty = $this->getJson($this->url('orders/' . $this->order->id . '/quality-check'), $this->headers())->assertOk()->json();
        $this->assertSame('pending', $empty['status']);

        LiveTripQcReading::create(['group_company_id' => $this->order->group_company_id, 'trip_type' => 'truck', 'trip_id' => $this->trips[0]->id, 'stage' => 'insp',
            'driver_id' => Driver::value('id'), 'slump_mm' => 95, 'temperature_c' => 28.5, 'cubes' => 6, 'remarks' => 'Site ready', 'recorded_at' => ScheduleClock::now()]);
        $q = $this->getJson($this->url('orders/' . $this->order->id . '/quality-check'), $this->headers())->assertOk()->json();

        $this->assertSame('verified', $q['status']);
        $this->assertSame('Site inspection · trip ' . $this->trips[0]->trip, $q['checkpoints'][0]['name']);
        $this->assertSame('Slump 95 mm · 28.5 °C · 6 cubes taken · Site ready', $q['checkpoints'][0]['note']);
    }

    // ------------------------------------------------------------------ notifications

    public function test_the_customer_is_told_once_when_a_truck_leaves_and_when_the_order_is_scheduled(): void
    {
        // The notifier looks at the orders of yesterday, today and tomorrow.
        LiveOrder::whereKey($this->order->id)->update(['delivery_date' => ScheduleClock::now()->format('Y-m-d H:i:s')]);
        $notifier = app(CustomerNotifier::class);
        $mine = fn (string $category) => CustomerNotification::where('customer_id', $this->customer->id)->where('order_id', $this->order->id)->where('category', $category);

        $notifier->run();
        $this->assertSame(1, $mine('order_scheduled')->count(), 'told when the order is scheduled');

        $this->startTrip();
        $notifier->run();
        $notifier->run();
        $this->assertSame(1, $mine('truck_on_the_way')->count(), 'told once that the truck left the plant');
        $this->assertSame(1, $mine('order_scheduled')->count());
        $this->assertStringContainsString($this->order->order_no, $mine('truck_on_the_way')->first()->body);
    }

    public function test_an_old_event_is_not_told(): void
    {
        $old = ScheduleClock::now()->subHours(10);
        LiveOrder::whereKey($this->order->id)->update(['delivery_date' => ScheduleClock::now()->format('Y-m-d H:i:s')]);
        LiveOrderSchedule::whereKey($this->trips[0]->id)->update(['actual_loading_start' => $old->copy()->subHour(), 'actual_travel_start' => $old]);
        app(CustomerNotifier::class)->run();

        $this->assertSame(0, CustomerNotification::where('customer_id', $this->customer->id)->where('category', 'truck_on_the_way')->count());
    }

    public function test_the_list_reads_and_marks_notifications_and_registers_a_device(): void
    {
        $n = CustomerNotification::create(['customer_id' => $this->customer->id, 'category' => 'delayed', 'title' => 'Delivery running late', 'body' => 'x', 'order_id' => $this->order->id]);
        CustomerNotification::create(['customer_id' => $this->otherOrder->customer_id, 'category' => 'delayed', 'title' => 'Not mine', 'body' => 'y', 'order_id' => $this->otherOrder->id]);

        $list = $this->getJson($this->url('notifications'), $this->headers())->assertOk()->json();
        $this->assertSame(1, $list['unreadCount']);
        $this->assertSame(['Delivery running late'], array_column($list['items'], 'title'), 'only his own');

        $this->patchJson($this->url('notifications/' . $n->id), [], $this->headers())->assertOk();
        $this->assertSame(0, $this->getJson($this->url('notifications'), $this->headers())->json('unreadCount'));
        $this->postJson($this->url('notifications/mark-all-read'), [], $this->headers())->assertOk();

        $this->postJson($this->url('devices'), ['token' => 'fcm-test-token', 'platform' => 'android'], $this->headers())->assertOk()->assertJsonPath('registered', true);
        $this->deleteJson($this->url('devices'), ['token' => 'fcm-test-token'], $this->headers())->assertOk();
    }
}

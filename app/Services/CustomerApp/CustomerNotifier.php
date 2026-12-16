<?php

namespace App\Services\CustomerApp;

use App\Helpers\ConstantHelper;
use App\Helpers\ScheduleClock;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\LiveOrder;
use App\Models\LiveOrderSchedule;
use App\Services\Stages\TripForecast;
use Carbon\Carbon;

/**
 * Tells the customers, in the notification list of the app and by push, about their orders (customer:notify, every minute):
 *
 *   order_scheduled   the order was published: when it is planned
 *   time_changed      its planned time changed
 *   truck_left_plant  a truck left the plant for the site
 *   truck_arrived     a truck is at the site
 *   pouring_started   the first truck started pouring
 *   delayed           the delivery runs late (told again each time the delay grows by delay_step_minutes)
 *   delivered         the whole order is delivered
 *
 * It only reads the schedule and writes notifications: the scheduling engine and the stages are not touched. Each event is
 * written once per customer, order and (truck) trip: what was told is kept in the notification's `data.sig`.
 */
class CustomerNotifier
{
    public function __construct(private CustomerPush $push, private CustomerOrders $orders, private TripForecast $forecast) {}

    /** @return int how many notifications were written */
    public function run(): int
    {
        $written = 0;
        $from = ScheduleClock::now()->subDays((int) config('customer_app.notify.days_back', 1))->toDateString();
        $to = ScheduleClock::now()->addDays((int) config('customer_app.notify.days_ahead', 1))->toDateString();

        $orders = LiveOrder::where('status', ConstantHelper::ACTIVE)->whereNull('deleted_at')->whereNotNull('customer_id')
            ->whereDate('delivery_date', '>=', $from)->whereDate('delivery_date', '<=', $to)->get();
        $customers = Customer::withoutGlobalScopes()->whereIn('id', $orders->pluck('customer_id')->unique())->where('status', ConstantHelper::ACTIVE)->get()->keyBy('id');

        foreach ($orders as $order) {
            if ($customers->has($order->customer_id)) {
                try {
                    $written += $this->order($customers[$order->customer_id], $order);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        return $written;
    }

    /** The events of one order. */
    private function order(Customer $customer, LiveOrder $order): int
    {
        $written = 0;
        $trips = LiveOrderSchedule::where('order_id', $order->id)->where('status', ConstantHelper::ACTIVE)->orderBy('trip')->get();
        $what = 'Order ' . $order->order_no . ($order->site ? ' · ' . $order->site : '');

        $slot = $order->planned_start_time ? Carbon::parse($order->planned_start_time)->format('D j M, g:i A') : null;
        // Told when it is published (an order that already started was not news: skip it).
        if (! $trips->contains(fn ($t) => $t->actual_loading_start)) {
            $written += $this->once($customer, $order, 'order_scheduled', 'order_scheduled', 'Order scheduled', $what . ($slot ? ' is planned for ' . $slot . '.' : ' is scheduled.'));
        }
        // The planned time changed after the customer was told once.
        $told = $this->last($customer, $order, ['order_scheduled', 'time_changed']);
        if ($slot && $told && ($told->data['slot'] ?? $slot) !== $slot) {
            $written += $this->write($customer, $order, 'time_changed', 'Delivery time changed', $what . ' is now planned for ' . $slot . '.', ['slot' => $slot]);
        } elseif ($told && ! isset($told->data['slot']) && $slot) {
            $told->update(['data' => ($told->data ?? []) + ['slot' => $slot]]);
        }

        foreach ($trips as $trip) {
            $truck = 'Order ' . $order->order_no . ': truck ' . $trip->transit_mixer . ' (trip ' . $trip->trip . ')';
            if ($this->recent($trip->actual_travel_start)) {
                $written += $this->once($customer, $order, 'truck_left_plant:' . $trip->id, 'truck_on_the_way', 'Truck on the way', $truck . ' left the plant for ' . ($order->site ?: 'your site') . '.');
            }
            if ($this->recent($trip->actual_travel_end)) {
                $written += $this->once($customer, $order, 'truck_arrived:' . $trip->id, 'truck_arrived', 'Truck at your site', $truck . ' has arrived.');
            }
        }
        if ($trips->contains(fn ($t) => $this->recent($t->actual_pouring_start))) {
            $written += $this->once($customer, $order, 'pouring_started', 'pouring_started', 'Pouring started', $what . ': pouring has started.');
        }
        if ($trips->isNotEmpty() && $trips->every(fn ($t) => $t->actual_pouring_end) && $this->recent($trips->max('actual_pouring_end'))) {
            return $written + $this->once($customer, $order, 'delivered', 'delivered', 'Delivery complete', $what . ' has been delivered. Thank you.');
        }

        if ($trips->contains(fn ($t) => $t->actual_loading_start)) {
            $f = $this->forecast->forOrder($order);
            $delay = (int) $f['delayMinutes'];
            if ($f['status'] === 'delayed' && $delay > 0) {
                $step = max(1, (int) config('customer_app.notify.delay_step_minutes', 15));
                $bucket = (int) floor($delay / $step);
                $finish = $f['forecastFinish'] ? Carbon::parse($f['forecastFinish'])->format('g:i A') : null;
                $written += $this->once($customer, $order, 'delayed:' . $bucket, 'delayed', 'Delivery running late',
                    $what . ' is running about ' . $delay . ' minutes late' . ($finish ? ' and should finish around ' . $finish : '') . '.');
            }
        }

        return $written;
    }

    /** An event is news only for a while: the first run after a deploy must not tell about yesterday. */
    private function recent($time): bool
    {
        return $time && Carbon::parse($time)->gt(ScheduleClock::now()->subMinutes((int) config('customer_app.notify.max_age_minutes', 180)));
    }

    private function last(Customer $customer, LiveOrder $order, array $categories): ?CustomerNotification
    {
        return CustomerNotification::where('customer_id', $customer->id)->where('order_id', $order->id)->whereIn('category', $categories)->latest('id')->first();
    }

    /** Writes the notification unless this event (sig) of the order was told already. */
    private function once(Customer $customer, LiveOrder $order, string $sig, string $category, string $title, string $body): int
    {
        $told = CustomerNotification::where('customer_id', $customer->id)->where('order_id', $order->id)->where('category', $category)->get()
            ->contains(fn ($n) => ($n->data['sig'] ?? null) === $sig);
        if ($told) {
            return 0;
        }
        $slot = $order->planned_start_time ? Carbon::parse($order->planned_start_time)->format('D j M, g:i A') : null;

        return $this->write($customer, $order, $category, $title, $body, ['sig' => $sig] + ($category === 'order_scheduled' && $slot ? ['slot' => $slot] : []));
    }

    private function write(Customer $customer, LiveOrder $order, string $category, string $title, string $body, array $data): int
    {
        CustomerNotification::create(['customer_id' => $customer->id, 'category' => $category, 'title' => $title, 'body' => mb_substr($body, 0, 1000),
            'order_id' => $order->id, 'data' => $data]);
        // The phone is told too (nothing happens while no Firebase key is set).
        $this->push->send((int) $customer->id, $title, $body, ['category' => $category, 'orderId' => $order->id]);

        return 1;
    }
}

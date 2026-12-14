<?php

namespace App\Services\Stages;

use App\Helpers\ConstantHelper;
use App\Helpers\ScheduleClock;
use App\Models\LiveForecastNotification;
use App\Models\LiveOrder;
use App\Models\LiveOrderSchedule;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Tells the people who have to act on the live forecast, in the bell of the header:
 *  - a trip is late and the forecast proposes an action: the Production Manager (the approver roles), once per proposed action;
 *  - the Production Manager approved or rejected it: the Dispatch team (the other staff of the company), every time.
 * It only writes notifications: the schedule is never changed.
 */
class ForecastNotifier
{
    /** How many orders the late check looks at in one run. */
    private const MAX_ORDERS = 300;

    /** The orders that can be late: with a trip that is not finished and not long past. @return Collection<int, LiveOrder> */
    public function candidateOrders(): Collection
    {
        $since = ScheduleClock::now()->subDay();
        $ids = LiveOrderSchedule::where('status', ConstantHelper::ACTIVE)->whereNull('actual_return_end')->where('planned_return_end', '>=', $since)
            ->distinct()->limit(self::MAX_ORDERS)->pluck('order_id');

        return LiveOrder::whereIn('id', $ids)->get();
    }

    /** The late check of one order: the Production Manager is told once for every action the forecast proposes. Returns how many were told. */
    public function lateOrder(LiveOrder $order, ?array $forecast = null): int
    {
        $forecast ??= app(TripForecast::class)->forOrder($order);
        $action = $forecast['action'] ?? null;
        if (! $action) {
            return 0;
        }
        $told = 0;
        foreach ($this->people((array) config('wialon.forecast.approver_roles', []), $order) as $user) {
            $exists = LiveForecastNotification::where('user_id', $user->id)->where('order_id', $order->id)->where('type', LiveForecastNotification::LATE)->where('action_key', $action['key'])->exists();
            if ($exists) {
                continue;
            }
            LiveForecastNotification::create([
                'group_company_id' => $order->group_company_id, 'order_id' => $order->id, 'user_id' => $user->id, 'type' => LiveForecastNotification::LATE, 'action_key' => $action['key'], 'created_at' => ScheduleClock::now(), 'updated_at' => ScheduleClock::now(),
                'title' => 'Order ' . $order->order_no . ' is late: your decision is needed',
                'body' => $action['text'], 'url' => $this->url($order),
            ]);
            $told++;
        }

        return $told;
    }

    /** The decision of the Production Manager: the Dispatch team is told. Returns how many were told. */
    public function decided(LiveOrder $order, string $actionKey, string $actionText, string $status, User $decider): int
    {
        $told = 0;
        $dispatch = $this->people((array) config('wialon.forecast.dispatch_roles', config('wialon.forecast.approver_roles', [])), $order)->where('id', '!=', $decider->id);
        foreach ($dispatch as $user) {
            LiveForecastNotification::create([
                'group_company_id' => $order->group_company_id, 'order_id' => $order->id, 'user_id' => $user->id, 'type' => LiveForecastNotification::DECISION, 'action_key' => $actionKey, 'created_at' => ScheduleClock::now(), 'updated_at' => ScheduleClock::now(),
                'title' => 'Order ' . $order->order_no . ': ' . ($status === 'approved' ? 'approved' : 'rejected') . ' by ' . $decider->name,
                'body' => ($status === 'approved' ? 'Approved: ' : 'Rejected: ') . $actionText . ($status === 'approved' ? ' Dispatch carries it out.' : ''), 'url' => $this->url($order),
            ]);
            $told++;
        }

        return $told;
    }

    /** A driver declined a trip in the driver app: the Dispatch team is told, so the trip is given to another truck. Returns how many were told. */
    public function declined(LiveOrder $order, string $tripName, string $driverName, string $reason, int $tripId, string $type): int
    {
        return $this->tellDispatch($order, LiveForecastNotification::DECLINED, 'declined:' . $type . ':' . $tripId,
            'Order ' . $order->order_no . ': ' . $driverName . ' declined ' . strtolower($tripName),
            'Reason: ' . ($reason !== '' ? $reason : 'none given') . '. Give the trip to another truck.');
    }

    /** The Dispatch team (the dispatch roles of the order's company) is told something a driver reported. Returns how many were told. */
    public function tellDispatch(LiveOrder $order, string $type, string $key, string $title, string $body): int
    {
        $told = 0;
        foreach ($this->people((array) config('wialon.forecast.dispatch_roles', config('wialon.forecast.approver_roles', [])), $order) as $user) {
            LiveForecastNotification::create([
                'group_company_id' => $order->group_company_id, 'order_id' => $order->id, 'user_id' => $user->id, 'type' => $type, 'action_key' => $key,
                'created_at' => ScheduleClock::now(), 'updated_at' => ScheduleClock::now(),
                'title' => $title, 'body' => $body, 'url' => $this->url($order),
            ]);
            $told++;
        }

        return $told;
    }

    /** The staff of the order's company with one of the roles. @param array<int, string> $roles @return Collection<int, User> */
    private function people(array $roles, LiveOrder $order): Collection
    {
        return User::whereHas('role', fn ($q) => $q->whereIn('name', $roles))
            ->whereHas('access_rights', fn ($q) => $q->where('group_company_id', $order->group_company_id))->get();
    }

    private function url(LiveOrder $order): string
    {
        return route('web.order.live.schedule', ['company_id' => $order->group_company_id, 'schedule_date' => \Carbon\Carbon::parse($order->delivery_date)->toDateString()]);
    }
}

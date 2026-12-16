<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiGenericException;
use App\Helpers\ConstantHelper;
use App\Helpers\LiveOrderReScheduleHelper;
use App\Models\ChatRoom;
use App\Models\CompanyLocation;
use App\Models\CustomerProjectSite;
use App\Models\DriverTransitMixer;
use App\Models\LiveOrder;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\TransitMixer;
use App\Services\FirestoreService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use App\Lib\Validations\LiveOrderSchedule as Validator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use View;

class LiveOrderController extends Controller
{
    public function getAssignedResources(Request $request)
    {
        try {
            $trip = LiveOrderSchedule::find($request -> id);
            if (isset($trip)) {
                $trip->temp= $trip->order?->order_temp_control ->first()?true:false;
                return array(
                    'data' => array(
                        'trip' => $trip
                    )
                );
            } else {
                return redirect() -> back() -> with('error', 'Trip not found');
            }
        } catch(Exception $ex) {
            throw new ApiGenericException($ex -> getMessage());
        }
    }

    public function assignTrip(Request $request)
    {
        // dd($request->all());
        $validator = (new Validator($request))->assignTrip();
        if ($validator->fails()) {
            return redirect() -> back() -> withInput() -> with(ConstantHelper::WARNING, $validator -> messages() -> first());
        }
        try {
            DB::beginTransaction();
            $trip = LiveOrderSchedule::find($request -> trip_id);
            $tm = TransitMixer::find($request -> transit_mixer_id);
            if (isset($trip))
            {
                $trip -> batching_plant_id = $request -> batching_plant_id ? $request -> batching_plant_id : $trip -> batching_plant_id;
                $trip -> transit_mixer_id = $request -> transit_mixer_id ? $request -> transit_mixer_id : $trip -> transit_mixer_id;
                if (isset($tm)) {
                    $trip -> transit_mixer = $tm -> truck_name;
                }
                $trip -> pump_id = $request -> pump_id ? $request -> pump_id : $trip -> pump_id;
                //Assign to pump trip
                $pumpTrip = LiveOrderPumpSchedule::where('order_id', $trip -> order_id) -> where('trip', $trip -> pump_trip) -> first();
            //    dd($pumpTrip);
                if (isset($pumpTrip)) {
                    if (!isset($pumpTrip -> pump_id)) {
                        $pumpTrip -> pump_id = $request -> pump_id ?? null;
                        $pumpTrip -> save();
                    }
                }
                $trip -> actual_loading_start = \App\Helpers\ScheduleClock::now();
                $driver = DriverTransitMixer::where([
                    ['transit_mixer_id', $trip -> transit_mixer_id],
                    ['status', ConstantHelper::ACTIVE]
                ]) -> first();
                if (isset($driver)) {
                    $trip -> driver_id = $driver -> driver_id;
                    $trip -> save();
                    $chatRoom = ChatRoom::where([
                        ['project_id', $trip ?-> order ?-> project_id],
                        ['entity_type', ConstantHelper::USER_TYPE_DRIVER],
                        ['entity_id', $driver -> driver_id],
                        ['status', ConstantHelper::ACTIVE],
                    ]) -> first();
                    if (!isset($chatRoom)) {
                        ChatRoom::create([
                            'project_id' => $trip ?-> order ?-> project_id,
                            'entity_id' => $driver -> driver_id,
                            'entity_type' => ConstantHelper::USER_TYPE_DRIVER,
                            'status' => ConstantHelper::ACTIVE
                        ]);
                    }
                    DB::commit();
                    $currentTime = \App\Helpers\ScheduleClock::now();
                    $delay = Carbon::parse($trip -> planned_loading_end) -> diffInMinutes($currentTime);
                    if($delay){
                       
                     //   $reshceduleOrders = LiveOrderReScheduleHelper::initializeReSchedule($trip, ConstantHelper::BATCHING, $currentTime);

                    }
                    return redirect() -> back() -> with(ConstantHelper::SUCCESS, 'Trip assigned successfully');
                } else {
                    DB::rollBack();
                    return redirect() -> back() -> with(ConstantHelper::WARNING, 'No Driver Assigned for this Transit Mixer');
                }
            } else {
                DB::rollBack();
                return redirect() -> back() -> with(ConstantHelper::WARNING, 'Trip not found');
            }
        } catch(Exception $ex) {
            DB::rollBack();
            return redirect() -> back() -> with('error', $ex -> getMessage());
        }
    }

    /**
     * Order-wise tracking for the admin popup: each truck of the live order with its trip, stage and the
     * Wialon position of its unit, from the database. The popup asks again every few seconds.
     */
    public function trackingStatus(Request $request, string $orderId)
    {
        $order = LiveOrder::findOrFail((int) $orderId);
        abort_unless(auth()->user()->access_rights->contains('group_company_id', $order->group_company_id), 403);

        return response()->json(app(\App\Services\Wialon\OrderTracking::class)->forOrder($order));
    }

    /** Forecast of a live order against its plan (read only). */
    public function forecastStatus(Request $request, string $orderId)
    {
        $order = LiveOrder::findOrFail((int) $orderId);
        abort_unless(auth()->user()->access_rights->contains('group_company_id', $order->group_company_id), 403);

        return response()->json($this->forecastPayload($order));
    }

    /** The Production Manager approves or rejects the action the forecast proposes. Only the decision is recorded; the schedule is not changed. */
    public function forecastDecide(Request $request, string $orderId)
    {
        $order = LiveOrder::findOrFail((int) $orderId);
        abort_unless(auth()->user()->access_rights->contains('group_company_id', $order->group_company_id), 403);
        abort_unless($this->canApproveForecast(auth()->user()), 403, 'Only the Production Manager can approve or reject an action.');
        $data = $request->validate(['action_key' => ['required', 'string', 'max:120'], 'decision' => ['required', 'in:approved,rejected'], 'note' => ['nullable', 'string', 'max:250']]);

        $action = app(\App\Services\Stages\TripForecast::class)->forOrder($order)['action'] ?? null;
        if (! $action || $action['key'] !== $data['action_key']) {
            return response()->json(['message' => 'This action is no longer proposed; the forecast has changed.'] + $this->forecastPayload($order), 422);
        }
        \App\Models\LiveForecastDecision::updateOrCreate(
            ['order_id' => $order->id, 'action_key' => $action['key']],
            ['group_company_id' => $order->group_company_id, 'action_text' => $action['text'], 'status' => $data['decision'], 'decided_by' => auth()->id(), 'decided_at' => \App\Helpers\ScheduleClock::now(), 'note' => $data['note'] ?? null]
        );
        \App\Models\LiveForecastDecisionLog::create(['group_company_id' => $order->group_company_id, 'order_id' => $order->id, 'action_key' => $action['key'], 'action_text' => $action['text'],
            'status' => $data['decision'], 'decided_by' => auth()->id(), 'decided_at' => \App\Helpers\ScheduleClock::now(), 'note' => $data['note'] ?? null]);
        // Dispatch is told what the Production Manager decided; a problem there never fails the decision.
        try {
            app(\App\Services\Stages\ForecastNotifier::class)->decided($order, $action['key'], $action['text'], $data['decision'], auth()->user());
        } catch (\Throwable $e) {
            logger()->warning('Forecast decision not told: ' . $e->getMessage());
        }

        return response()->json($this->forecastPayload($order));
    }

    /** The notifications of the live forecast for the user of the bell: the unread ones and the last read ones. */
    public function forecastNotifications(Request $request)
    {
        $rows = \App\Models\LiveForecastNotification::where('user_id', auth()->id())->orderByRaw('read_at is null desc')->orderByDesc('id')->limit(20)->get();

        return response()->json([
            'unread' => \App\Models\LiveForecastNotification::where('user_id', auth()->id())->whereNull('read_at')->count(),
            'items' => $rows->map(fn ($n) => ['id' => $n->id, 'type' => $n->type, 'title' => $n->title, 'body' => $n->body, 'url' => $n->url, 'read' => $n->read_at !== null,
                'at' => $n->created_at?->format('Y-m-d H:i')])->values(),
        ]);
    }

    public function forecastNotificationRead(Request $request, string $id)
    {
        \App\Models\LiveForecastNotification::where('user_id', auth()->id())->where('id', (int) $id)->whereNull('read_at')->update(['read_at' => \App\Helpers\ScheduleClock::now()]);

        return $this->forecastNotifications($request);
    }

    public function forecastNotificationsReadAll(Request $request)
    {
        \App\Models\LiveForecastNotification::where('user_id', auth()->id())->whereNull('read_at')->update(['read_at' => \App\Helpers\ScheduleClock::now()]);

        return $this->forecastNotifications($request);
    }

    private function forecastPayload(LiveOrder $order): array
    {
        return app(\App\Services\Stages\TripForecast::class)->forOrder($order) + ['canApprove' => $this->canApproveForecast(auth()->user())];
    }

    private function canApproveForecast($user): bool
    {
        return in_array($user->role?->name, (array) config('wialon.forecast.approver_roles', []), true);
    }

    /** The stages of every trip and pump job of a live order (Dispatch screen). */
    public function stagesStatus(Request $request, string $orderId)
    {
        $order = LiveOrder::findOrFail((int) $orderId);
        abort_unless(auth()->user()->access_rights->contains('group_company_id', $order->group_company_id), 403);

        return response()->json(app(\App\Services\Stages\OrderStages::class)->forOrder($order) + ['canAssignQc' => \App\Services\DriverApp\QcAssignment::canAssign(auth()->user())]);
    }

    /** Dispatch gives the order to a QC technician (or takes it off him). Only the roles of driver_app.qc.assign_roles may. */
    public function qcTechnician(Request $request, string $orderId)
    {
        $order = LiveOrder::findOrFail((int) $orderId);
        abort_unless(auth()->user()->access_rights->contains('group_company_id', $order->group_company_id), 403);
        if (! \App\Services\DriverApp\QcAssignment::canAssign(auth()->user())) {
            return response()->json(['message' => 'Your role cannot assign a QC technician.'], 403);
        }
        $data = $request->validate(['technician_id' => ['nullable', 'integer']]);
        $error = app(\App\Services\DriverApp\QcAssignment::class)->assign($order, $data['technician_id'] ?? null);
        if ($error) {
            return response()->json(['message' => $error], 422);
        }

        return response()->json(app(\App\Services\Stages\OrderStages::class)->forOrder($order->fresh()) + ['canAssignQc' => true]);
    }

    /** Dispatch starts a trip, finishes its current stage or corrects the times of a stage. Only actual times change. */
    public function stagesUpdate(Request $request, string $orderId)
    {
        $order = LiveOrder::findOrFail((int) $orderId);
        abort_unless(auth()->user()->access_rights->contains('group_company_id', $order->group_company_id), 403);
        $data = $request->validate([
            'type' => ['required', 'in:truck,pump'], 'id' => ['required', 'integer'], 'action' => ['required', 'in:start,finish,correct,cleaning_place'], 'place' => ['nullable', 'in:site,plant'],
            'stage' => ['nullable', 'string', 'max:20'], 'at' => ['nullable', 'string', 'max:20'], 'start' => ['nullable', 'string', 'max:20'], 'end' => ['nullable', 'string', 'max:20'],
        ]);
        $service = app(\App\Services\Stages\OrderStages::class);
        $error = $service->update($order, $data);
        if ($error) {
            return response()->json(['message' => $error], 422);
        }

        return response()->json($service->forOrder($order));
    }

    public function getOrderDetail(Request $request, String $orderId)
    {
        try {
            $order = LiveOrder::find($orderId);
            $data = LiveOrderSchedule::select('order_id', 'transit_mixer_id', 'driver_id', 'batching_qty', 'planned_travel_start', 'planned_travel_end') -> where([
                ['status', ConstantHelper::ACTIVE],
                ['order_id', $orderId]
            ]) -> whereNotNull('actual_travel_start') -> whereNull('actual_travel_end') -> with('driver_details', function ($query) {
                $query -> select('id','code', 'name', 'email_id', 'phone');
            }) -> with('transit_mixer_detail', function ($query) {
                $query -> select('id', 'truck_name', 'registration_no', 'truck_capacity');
            }) -> with('transit_mixer_location', function ($query) {
                $query -> select('id', 'transit_mixer_id', 'latitude', 'longitude');
            }) -> get();
            if (isset($order)) {
                $startLocation = CompanyLocation::find($order -> company_location_id);
                $endLocation = CustomerProjectSite::find($order -> site_id);

                $html = View::make('components.orders.partials.live_order_tracking_details', [
                    'orderDetail' => $order,
                    'trip_trucks' => $data,
                    'start_point' => array(
                        'latitude' => $startLocation ?-> latitude,
                        'longitude' => $startLocation ?-> longitude,
                        'name' => $startLocation ?-> site_name,
                    ),
                    'end_point' => array(
                        'latitude' => $endLocation ?-> latitude,
                        'longitude' => $endLocation ?-> longitude,
                        'name' => $endLocation ?-> name
                    ),

                ]) -> render();

                return response() -> json(['html' => $html]);
            } else {
                    throw new ApiGenericException("Order not found");
                }
        } catch(Exception $ex) {
            throw new ApiGenericException($ex -> getMessage() . $ex -> getLine());
        }
    }
}

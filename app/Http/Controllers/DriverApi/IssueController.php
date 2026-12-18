<?php

namespace App\Http\Controllers\DriverApi;

use App\Helpers\ConstantHelper;
use App\Http\Controllers\Controller;
use App\Models\DriverTripIssue;
use App\Models\LiveForecastNotification;
use App\Models\LiveOrderScheduleRejection;
use App\Models\RejectedQuantityReason;
use App\Models\TripReportReason;
use App\Services\DriverApp\DriverAppException;
use App\Services\DriverApp\DriverFiles;
use App\Services\DriverApp\DriverTrips;
use App\Services\Stages\ForecastNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 *   GET  reasons                   the lists of the problem, rejection and decline screens
 *   POST trips/{id}/rejection      load rejected at site: {reasonId, quantity, remarks?, photos[]}
 *   POST issues                    {type, tripId?, reasonId?, remarks?, delayMinutes?, photos[], latitude?, longitude?}
 *   GET  issues?status=open|resolved
 *
 * Dispatch (the bell of the header) is told about every problem and every rejected load.
 */
class IssueController extends Controller
{
    use Concerns;

    public const DECLINE_REASONS = [
        'Truck not available', 'Truck breakdown', 'Off duty / shift ended', 'Not feeling well', 'Other',
    ];

    /** The name the Optimizer's own screens give to the stage a rejection was reported in. */
    private const ACTIVITY = [
        'travel' => ConstantHelper::ON_SITE_TRAVEL, 'insp' => ConstantHelper::ON_SITE_INSP, 'waiting_for_pump' => ConstantHelper::ON_SITE_INSP,
        'pouring' => ConstantHelper::POURING, 'cleaning' => 'Cleaning at Site',
    ];

    public function __construct(private DriverTrips $trips, private ForecastNotifier $notifier) {}

    public function reasons(Request $request)
    {
        $company = $this->driver($request)->group_company_id;
        $own = fn ($q) => $q->where(fn ($w) => $w->where('group_company_id', $company)->orWhereNull('group_company_id'))->where('status', ConstantHelper::ACTIVE);

        return response()->json([
            'rejectionReasons' => $own(RejectedQuantityReason::query())->orderBy('id')->get()
                ->map(fn ($r) => ['id' => $r->id, 'reason' => $r->reason, 'description' => $r->description])->values(),
            'issueReasons'     => $own(TripReportReason::query())->orderBy('id')->get()
                ->map(fn ($r) => ['id' => $r->id, 'reason' => $r->reason, 'description' => $r->description])->values(),
            'issueTypes'       => [
                ['key' => 'breakdown',      'label' => 'Truck / pump breakdown'],
                ['key' => 'delay',          'label' => 'Running late'],
                ['key' => 'site_not_ready', 'label' => 'Site not ready'],
                ['key' => 'accident',       'label' => 'Accident'],
                ['key' => 'other',          'label' => 'Other'],
            ],
            'declineReasons'   => self::DECLINE_REASONS,
        ]);
    }

    public function rejection(Request $request, int $id)
    {
        return $this->guard(function () use ($request, $id) {
            $driver = $this->driver($request);
            $trip = $this->trips->find($driver, $id);
            if (! $trip || DriverTrips::typeOf($trip) !== DriverTrips::TRUCK) {
                throw new DriverAppException('TRIP_NOT_FOUND', 'Trip not found. It may have been reassigned.', 404);
            }
            $stage = DriverTrips::currentStage($trip);
            if (! isset(self::ACTIVITY[$stage])) {
                throw new DriverAppException('REJECTION_NOT_ALLOWED', 'A load can be rejected only after it reaches the site.', 409);
            }

            $max = (float) $trip->batching_qty;
            $data = $this->check($request, [
                'reasonId' => ['required', 'integer'],
                'quantity' => ['required', 'numeric', 'gt:0', 'max:' . $max],
                'remarks'  => ['nullable', 'string', 'max:1000'],
                'photos'   => ['nullable', 'array', 'max:5'],
                'photos.*' => ['image', 'max:5120'],
            ], ['quantity.max' => "Rejected quantity cannot be more than this trip's {$max} m³."]);

            $rejection = LiveOrderScheduleRejection::create([
                'trip_id'          => $trip->id,
                'reject_reason_id' => $data['reasonId'],
                'activity'         => self::ACTIVITY[$stage],
                'remarks'          => $data['remarks'] ?? null,
                'quantity'         => $data['quantity'],
            ]);
            foreach ((array) $request->file('photos', []) as $photo) {
                try {
                    $rejection->addMedia($photo)->toMediaCollection(ConstantHelper::TRIP_REJECT_IMG_COLLECTION);
                } catch (\Throwable $e) {
                    Log::warning('[DRIVER-APP] Rejection photo not saved', ['error' => $e->getMessage()]);
                }
            }

            $this->tellDispatch($trip, LiveForecastNotification::REJECTION, 'driver_rejection:' . $rejection->id,
                'Load rejected: order ' . $trip->order_no . ' trip ' . $trip->trip,
                trim((string) $driver->name) . ' reports ' . $data['quantity'] . ' m³ rejected at site. Arrange a replacement.');

            return response()->json(['rejection' => ['id' => $rejection->id, 'quantity' => (float) $rejection->quantity]], 201);
        });
    }

    public function store(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, [
                'type'         => ['required', 'in:' . implode(',', DriverTripIssue::TYPES)],
                'tripId'       => ['nullable', 'integer'],
                'reasonId'     => ['nullable', 'integer'],
                'remarks'      => ['required_if:type,other', 'nullable', 'string', 'max:1000'],
                'delayMinutes' => ['required_if:type,delay', 'nullable', 'integer', 'min:1', 'max:600'],
                'photos'       => ['nullable', 'array', 'max:5'],
                'photos.*'     => ['image', 'max:5120'],
                'latitude'     => ['nullable', 'numeric', 'between:-90,90'],
                'longitude'    => ['nullable', 'numeric', 'between:-180,180'],
            ], [
                'remarks.required_if'      => 'Describe the problem.',
                'delayMinutes.required_if' => 'How many minutes late?',
            ]);
            $driver = $this->driver($request);

            $trip = null;
            if (! empty($data['tripId'])) {
                $trip = $this->trips->find($driver, (int) $data['tripId']);
                if (! $trip) {
                    throw new DriverAppException('TRIP_NOT_FOUND', 'Trip not found. It may have been reassigned.', 404);
                }
            }

            $photos = [];
            foreach ((array) $request->file('photos', []) as $photo) {
                $photos[] = $this->storeImage($photo, 'issues');
            }

            $issue = DriverTripIssue::create([
                'driver_id'     => $driver->id,
                'trip_type'     => $trip ? DriverTrips::typeOf($trip) : null,
                'trip_id'       => $trip?->getKey(),
                'type'          => $data['type'],
                'reason_id'     => $data['reasonId'] ?? null,
                'remarks'       => $data['remarks'] ?? null,
                'delay_minutes' => $data['delayMinutes'] ?? null,
                'photo_paths'   => $photos ?: null,
                'latitude'      => $data['latitude'] ?? null,
                'longitude'     => $data['longitude'] ?? null,
                'status'        => 'open',
            ]);

            if ($trip) {
                $label = ['breakdown' => 'Breakdown', 'delay' => 'Delay', 'site_not_ready' => 'Site not ready', 'accident' => 'Accident', 'other' => 'Problem'][$data['type']];
                $this->tellDispatch($trip, LiveForecastNotification::ISSUE, 'driver_issue:' . $issue->id,
                    $label . ': order ' . $trip->order_no . ' trip ' . $trip->trip,
                    trim((string) $driver->name) . ($issue->delay_minutes ? " is {$issue->delay_minutes} min late" : ' reported a problem')
                    . ($issue->remarks ? ': ' . $issue->remarks : '.'));
            }

            return response()->json(['issue' => $this->issuePayload($issue)], 201);
        });
    }

    public function index(Request $request)
    {
        $status = in_array($request->query('status'), ['open', 'resolved'], true) ? $request->query('status') : null;

        $issues = DriverTripIssue::where('driver_id', $this->driver($request)->id)
            ->when($status, fn ($q) => $q->where('status', $status))
            ->latest('id')->limit(50)->get();

        return response()->json(['issues' => $issues->map(fn ($i) => $this->issuePayload($i))->values()]);
    }

    private function issuePayload(DriverTripIssue $issue): array
    {
        return [
            'id'           => $issue->id,
            'type'         => $issue->type,
            'tripType'     => $issue->trip_type,
            'tripId'       => $issue->trip_id,
            'remarks'      => $issue->remarks,
            'delayMinutes' => $issue->delay_minutes,
            'photoUrls'    => array_values(array_filter(array_map(fn ($p) => DriverFiles::url($p), $issue->photo_paths ?? []))),
            'status'       => $issue->status,
            'createdAt'    => $issue->created_at?->toIso8601String(),
            'resolvedAt'   => $issue->resolved_at?->toIso8601String(),
        ];
    }

    /** The Dispatch team is told; a failure to tell never loses the driver's report. */
    private function tellDispatch($trip, string $type, string $key, string $title, string $body): void
    {
        try {
            if ($order = $trip->order) {
                $this->notifier->tellDispatch($order, $type, $key, $title, $body);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}

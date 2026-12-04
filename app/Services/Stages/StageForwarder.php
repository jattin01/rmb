<?php

namespace App\Services\Stages;

use App\Helpers\ConstantHelper;
use App\Helpers\ScheduleClock;
use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\LiveTripStageEvent;
use App\Models\WialonSetting;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * A stage nobody updated moves on by itself, when the company chose it (Settings > GPS (Wialon) > Stages that are not updated).
 *
 * A stage is due when it has taken its planned time plus the tolerance the company set for that stage, counted from when
 * it actually started. A stage without a tolerance never moves on by itself. The stage ends at that due time with the
 * source "auto"; a stage already recorded by GPS or Dispatch is never changed. Only actual times are written.
 */
class StageForwarder
{
    public function __construct(private TripStages $stages) {}

    /** @return int stages moved on */
    public function run(WialonSetting $settings): int
    {
        $tolerance = $this->tolerance($settings);
        if (! $settings->stage_forward || ! $tolerance) {
            return 0;
        }
        $companyId = (int) $settings->group_company_id;
        $now = ScheduleClock::now();
        $since = $now->copy()->subHours(24);
        $moved = 0;

        $trucks = LiveOrderSchedule::where('group_company_id', $companyId)->where('status', ConstantHelper::ACTIVE)->whereNotNull('actual_loading_start')
            ->where('actual_loading_start', '>=', $since)->where(function ($q) {
                $q->whereNull('actual_return_end')->orWhere(fn ($p) => $p->where('cleaning_place', 'plant')->whereNull('actual_cleaning_end'));
            })->get();
        $pumps = LiveOrderPumpSchedule::where('group_company_id', $companyId)->where('status', ConstantHelper::ACTIVE)->whereNotNull('actual_qc_start')
            ->where('actual_qc_start', '>=', $since)->whereNull('actual_return_end')->get();

        foreach ($trucks->concat($pumps) as $trip) {
            $moved += $this->forward($trip, $tolerance, $now) ? 1 : 0;
        }

        return $moved;
    }

    private function forward(Model $trip, array $tolerance, Carbon $now): bool
    {
        $stage = TripStages::current($trip);
        if (! $stage || ! isset($tolerance[$stage])) {
            return false;
        }
        $planned = $trip->{"planned_{$stage}_time"};
        $planned = $planned !== null ? (int) $planned : (int) Carbon::parse($trip->{"planned_{$stage}_start"})->diffInMinutes(Carbon::parse($trip->{"planned_{$stage}_end"}));
        $due = Carbon::parse($trip->{"actual_{$stage}_start"})->addMinutes($planned + $tolerance[$stage]);
        if ($now->lt($due)) {
            return false;
        }

        return $this->stages->finish($trip, $stage, $due, LiveTripStageEvent::AUTO, null, null, 'Planned time and tolerance passed.');
    }

    /** @return array<string, int> minutes per stage, only the stages the company filled in */
    public function tolerance(WialonSetting $settings): array
    {
        $out = [];
        foreach ((array) $settings->stage_tolerance as $stage => $minutes) {
            if ($minutes !== null && $minutes !== '' && is_numeric($minutes) && in_array($stage, TripStages::STAGES, true)) {
                $out[$stage] = max(0, min(600, (int) $minutes));
            }
        }

        return $out;
    }
}

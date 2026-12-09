<?php

namespace App\Services\Resources;

use App\Models\LiveOrderPumpSchedule;
use App\Models\LiveOrderSchedule;
use App\Models\Pump;
use App\Models\TransitMixer;
use App\Services\Wialon\VehicleSync;
use Illuminate\Support\Facades\DB;

/**
 * Applies a list of changes to the mixers and pumps (rename, capacity or size, active / inactive, move to another
 * company, add, delete), the way the resources sheet of RMB asks for them.
 *
 * check() changes nothing: it returns what each item would do and the problems found (a name already taken, a vehicle
 * that is not found, a vehicle with a trip that is not finished). apply() runs the items that have no problem inside
 * one transaction and returns the old values of every changed row, so the change can be undone. A delete is a soft delete.
 *
 * An item: {type: truck|pump, action: update|rename|move|add|delete, id, name, capacity, status, company, pump_type}
 */
class ResourcePlan
{
    /** @return array{rows: array<int, array>, problems: int} */
    public function check(array $items, bool $force = false): array
    {
        $this->setLeaving($items);
        $rows = [];
        $problems = 0;
        $final = $this->finalNames($items);
        $seen = [];

        foreach ($items as $i => $it) {
            $row = ['n' => $i + 1, 'type' => $it['type'], 'action' => $it['action'], 'id' => $it['id'] ?? null, 'before' => null, 'after' => $this->describeAfter($it), 'problem' => null];
            $model = $this->find($it);
            $company = (int) ($it['company'] ?? $model?->group_company_id ?? 0);

            if ($it['action'] !== 'add' && ! $model) {
                $row['problem'] = 'not found';
            } else {
                $row['before'] = $model ? $this->describe($model) : null;
                $name = $it['name'] ?? null;
                if ($name !== null && in_array($it['action'], ['rename', 'move', 'add'], true)) {
                    $key = VehicleSync::nameKey($name);
                    $clash = $final[$key] ?? [];
                    if (count($clash) > 1) {
                        $row['problem'] = 'two items of the plan give the name ' . $name;
                    } elseif ($this->takenByOther($it['type'], $name, $model?->id)) {
                        $row['problem'] = 'the name ' . $name . ' is already used by another vehicle';
                    }
                }
                if (! $row['problem'] && in_array($it['action'], ['rename', 'delete', 'move'], true) && $model && ! $force && $this->hasOpenTrip($it['type'], $model)) {
                    $row['problem'] = 'has a trip that is not finished';
                }
            }
            if (! $row['problem'] && $model) {
                $key = $it['type'] . ':' . $model->id;
                if (isset($seen[$key])) {
                    $row['problem'] = 'the same vehicle is in two items of the plan';
                }
                $seen[$key] = true;
            }
            $problems += $row['problem'] ? 1 : 0;
            $rows[] = $row;
        }

        return ['rows' => $rows, 'problems' => $problems];
    }

    /** @return array{applied: int, skipped: int, backup: array<int, array>} */
    public function apply(array $items, bool $force = false): array
    {
        $check = $this->check($items, $force);
        $backup = [];
        $applied = 0;
        $skipped = 0;

        DB::transaction(function () use ($items, $check, &$backup, &$applied, &$skipped) {
            foreach ($items as $i => $it) {
                if ($check['rows'][$i]['problem']) {
                    $skipped++;
                    continue;
                }
                $model = $this->find($it);
                $backup[] = ['type' => $it['type'], 'action' => $it['action'], 'id' => $model?->id, 'before' => $model ? $model->only($this->columns($it['type'])) + ['deleted_at' => $model->deleted_at] : null];
                match ($it['action']) {
                    'add' => $this->add($it),
                    'delete' => $model->delete(),
                    default => $this->change($model, $it),
                };
                $applied++;
            }
        });

        return ['applied' => $applied, 'skipped' => $skipped, 'backup' => $backup];
    }

    // ------------------------------------------------------------------

    private function change($model, array $it): void
    {
        $capacityColumn = $it['type'] === 'truck' ? 'truck_capacity' : 'pump_capacity';
        $nameColumn = $it['type'] === 'truck' ? 'truck_name' : 'pump_name';
        if (isset($it['name']) && in_array($it['action'], ['rename', 'move'], true)) {
            $model->{$nameColumn} = $it['name'];
        }
        if (isset($it['capacity'])) {
            $model->{$capacityColumn} = (float) $it['capacity'];
        }
        if (isset($it['status'])) {
            $model->status = $it['status'];
        }
        if (isset($it['pump_type']) && $it['type'] === 'pump') {
            $model->type = $it['pump_type'];
        }
        if ($it['action'] === 'move' && isset($it['company'])) {
            $model->group_company_id = (int) $it['company'];
            if ($it['type'] === 'truck') {
                $model->driver_id = null;
            }
        }
        $model->save();
    }

    /** A new vehicle copies the fixed fields (loading time, type, registration) of a vehicle of the same company. */
    private function add(array $it): void
    {
        $company = (int) $it['company'];
        if ($it['type'] === 'truck') {
            $ref = TransitMixer::withoutGlobalScopes()->where('group_company_id', $company)->whereNull('deleted_at')->orderBy('id')->first();
            $m = new TransitMixer(['group_company_id' => $company, 'truck_name' => $it['name'], 'truck_capacity' => (float) $it['capacity'],
                'registration_no' => $it['name'], 'loading_time' => $ref?->loading_time ?? 15, 'description' => null]);
            $m->group_id = $ref?->group_id;
            $m->status = $it['status'] ?? 'Active';
            $m->save();

            return;
        }
        $ref = Pump::withoutGlobalScopes()->where('group_company_id', $company)->whereNull('deleted_at')->orderBy('id')->first();
        $p = new Pump(['group_company_id' => $company, 'pump_name' => $it['name'], 'pump_capacity' => (float) $it['capacity'],
            'type' => $ref?->type ?? 'Boom Pump', 'installation_time' => $ref?->installation_time]);
        $p->status = $it['status'] ?? 'Active';
        $p->save();
    }

    private function find(array $it)
    {
        if (empty($it['id'])) {
            return null;
        }
        $class = $it['type'] === 'truck' ? TransitMixer::class : Pump::class;

        return $class::withoutGlobalScopes()->whereNull('deleted_at')->find($it['id']);
    }

    private function columns(string $type): array
    {
        return $type === 'truck'
            ? ['id', 'group_company_id', 'driver_id', 'truck_name', 'truck_capacity', 'status']
            : ['id', 'group_company_id', 'pump_name', 'pump_capacity', 'type', 'status'];
    }

    private function describe($m): string
    {
        return $m instanceof TransitMixer
            ? "{$m->truck_name} ({$m->truck_capacity}, {$m->status}, company {$m->group_company_id})"
            : "{$m->pump_name} ({$m->pump_capacity}, {$m->status}, company {$m->group_company_id})";
    }

    private function describeAfter(array $it): string
    {
        return match ($it['action']) {
            'delete' => 'deleted',
            default => trim(($it['name'] ?? '') . ' ' . (isset($it['capacity']) ? '(' . $it['capacity'] . ($it['type'] === 'truck' ? ' m3' : ' size') . ')' : '')
                . (isset($it['status']) ? ' ' . $it['status'] : '') . (isset($it['company']) && $it['action'] !== 'rename' ? ' company ' . $it['company'] : '')),
        };
    }

    /** name key => the items that end with it (after renames, moves and deletes): a unit name is unique in the whole system. */
    private function finalNames(array $items): array
    {
        $out = [];
        foreach ($items as $i => $it) {
            if ($it['action'] === 'delete' || ! isset($it['name']) || ! in_array($it['action'], ['rename', 'move', 'add'], true)) {
                continue;
            }
            $out[VehicleSync::nameKey($it['name'])][] = $i;
        }

        return $out;
    }

    /** Another vehicle (a mixer or a pump, of any company; not one the plan renames, moves away or deletes) already has this name. */
    private function takenByOther(string $type, string $name, ?int $selfId): bool
    {
        $key = VehicleSync::nameKey($name);
        foreach (['truck' => [TransitMixer::class, 'truck_name'], 'pump' => [Pump::class, 'pump_name']] as $t => [$class, $col]) {
            foreach ($class::withoutGlobalScopes()->whereNull('deleted_at')->when($t === $type && $selfId, fn ($q) => $q->whereKeyNot($selfId))->get([$col, 'id']) as $v) {
                if (VehicleSync::nameKey((string) $v->{$col}) === $key && ! $this->leavesThePlan($t, (int) $v->id)) {
                    return true;
                }
            }
        }

        return false;
    }

    private array $leaving = [];

    public function setLeaving(array $items): self
    {
        $this->leaving = [];
        foreach ($items as $it) {
            if (! empty($it['id']) && ($it['action'] === 'delete' || ($it['action'] === 'rename' || $it['action'] === 'move') && isset($it['name']))) {
                $this->leaving[$it['type']][(int) $it['id']] = true;
            }
        }

        return $this;
    }

    private function leavesThePlan(string $type, int $id): bool
    {
        return isset($this->leaving[$type][$id]);
    }

    /** A trip of this vehicle that is not finished and not long past: renaming or deleting the vehicle would break it. */
    private function hasOpenTrip(string $type, $model): bool
    {
        $since = \App\Helpers\ScheduleClock::now()->subDay();
        if ($type === 'truck') {
            return LiveOrderSchedule::where('status', 'Active')->whereNull('actual_return_end')->where('planned_return_end', '>=', $since)
                ->where(fn ($q) => $q->where('transit_mixer_id', $model->id)->orWhere('transit_mixer', $model->truck_name))->exists();
        }

        return LiveOrderPumpSchedule::where('status', 'Active')->whereNull('actual_return_end')->where('planned_return_end', '>=', $since)
            ->where(fn ($q) => $q->where('pump_id', $model->id)->orWhere('pump', $model->pump_name))->exists();
    }
}

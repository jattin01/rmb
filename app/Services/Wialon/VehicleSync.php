<?php

namespace App\Services\Wialon;

use App\Models\Pump;
use App\Models\TransitMixer;
use App\Models\WialonSetting;
use App\Models\WialonUnit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads the company's Wialon vehicles into wialon_units and links them to the
 * Optimizer's mixers and pumps BY NAME.
 *
 *  - A unit whose name code is a mixer / pump code and has no link yet is linked to the one
 *    mixer / pump of the company with the same name ("TM 188" = "TM-188" = "TM-0188").
 *  - Names are never guessed: no match, two units with the same name, or two vehicles with
 *    the same name leave the unit unlinked and flagged in `issue` for the company to resolve.
 *  - A link, once made, is kept by the Wialon unit ID. If the unit is renamed in Wialon the
 *    link is kept and the changed name is flagged (`issue` = name_changed).
 *  - Nothing is created, changed or deleted in the Optimizer's vehicles, or in Wialon.
 */
class VehicleSync
{
    /** Sync and record the result on the settings row; never throws. */
    public function syncAndRecord(WialonSetting $settings): array
    {
        try {
            $summary = $this->run($settings, WialonClient::for($settings)->units());
            $settings->forceFill([
                'last_sync_at' => now(), 'last_sync_ok' => true,
                'last_sync_message' => "{$summary['units']} units read: {$summary['linked']} linked, {$summary['unmatched']} to link, {$summary['flagged']} flagged.",
            ])->save();

            return ['ok' => true] + $summary;
        } catch (WialonException $e) {
            $settings->forceFill(['last_sync_at' => now(), 'last_sync_ok' => false, 'last_sync_message' => mb_substr($e->getMessage(), 0, 500)])->save();

            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /** @param array $units core/search_items items */
    public function run(WialonSetting $settings, array $units): array
    {
        $companyId = (int) $settings->group_company_id;
        $codes = $settings->codeMap();
        $now = now();

        $vehicles = [
            'mixer' => TransitMixer::withoutGlobalScopes()->where('group_company_id', $companyId)->get(['id', 'truck_name'])
                ->map(fn ($m) => ['id' => (int) $m->id, 'name' => (string) $m->truck_name]),
            'pump'  => Pump::withoutGlobalScopes()->where('group_company_id', $companyId)->get(['id', 'pump_name'])
                ->map(fn ($p) => ['id' => (int) $p->id, 'name' => (string) $p->pump_name]),
        ];
        $byId = collect($vehicles)->map(fn (Collection $list) => $list->keyBy('id'));
        $byKey = collect($vehicles)->map(fn (Collection $list) => $list->groupBy(fn ($v) => self::nameKey($v['name'])));

        // Two units with the same name in Wialon: neither is linked by name.
        $unitKeyCount = collect($units)->map(fn ($u) => self::nameKey((string) ($u['nm'] ?? '')))->countBy();

        $existing = WialonUnit::forCompany($companyId)->get()->keyBy('wialon_id');
        $taken = $existing->filter(fn ($u) => $u->vehicle_id && ! $u->removed_at)->map(fn ($u) => "{$u->vehicle_type}:{$u->vehicle_id}")->flip();
        $seen = [];

        DB::transaction(function () use ($units, $companyId, $codes, $now, $byId, $byKey, $existing, $unitKeyCount, &$taken, &$seen) {
            foreach ($units as $u) {
                $wialonId = (int) ($u['id'] ?? 0);
                if (! $wialonId) {
                    continue;
                }
                $seen[] = $wialonId;
                $name = trim((string) ($u['nm'] ?? ''));
                $profile = collect($u['pflds'] ?? [])->mapWithKeys(fn ($f) => [($f['n'] ?? '') => $f['v'] ?? null]);
                $pos = $u['pos'] ?? null;

                $row = $existing[$wialonId] ?? new WialonUnit(['group_company_id' => $companyId, 'wialon_id' => $wialonId]);
                $oldKey = $row->name_key;
                $newKey = mb_substr(self::nameKey($name), 0, 60);
                $row->fill([
                    'name'            => mb_substr($name, 0, 255),
                    'name_key'        => $newKey,
                    'code'            => self::code($name),
                    'plate'           => self::clean($profile['registration_plate'] ?? null, 60),
                    'vehicle_class'   => self::clean($profile['vehicle_class'] ?? null, 60),
                    'brand'           => self::clean($profile['brand'] ?? null, 255),
                    'model'           => self::clean($profile['model'] ?? null, 255),
                    'last_message_at' => ! empty($u['lmsg']['t']) ? Carbon::createFromTimestamp($u['lmsg']['t']) : $row->last_message_at,
                    'last_lat'        => $pos['y'] ?? $row->last_lat,
                    'last_lng'        => $pos['x'] ?? $row->last_lng,
                    'last_speed'      => isset($pos['s']) ? max(0, (int) $pos['s']) : $row->last_speed,
                    'synced_at'       => $now,
                    'removed_at'      => null,
                    'issue'           => null,
                ]);

                // The linked vehicle was deleted: the unit is free again.
                if ($row->vehicle_id && ! isset($byId[$row->vehicle_type][$row->vehicle_id])) {
                    $taken->forget("{$row->vehicle_type}:{$row->vehicle_id}");
                    $row->fill(['vehicle_type' => null, 'vehicle_id' => null, 'link_source' => null]);
                }

                $type = $codes[$row->code] ?? null;
                if ($row->vehicle_id) {
                    // Linked: a renamed unit keeps its link but is flagged.
                    if ($oldKey && $oldKey !== $newKey) {
                        $row->issue = 'name_changed';
                    }
                } elseif ($type && $row->link_source !== 'unlinked') {
                    $same = $byKey[$type][$newKey] ?? collect();
                    $free = $same->reject(fn ($v) => $taken->has("{$type}:{$v['id']}"));
                    if (($unitKeyCount[$newKey] ?? 0) > 1) {
                        $row->issue = 'duplicate_unit';
                    } elseif ($same->count() > 1) {
                        $row->issue = 'duplicate_vehicle';
                    } elseif ($free->count() === 1) {
                        $row->fill(['vehicle_type' => $type, 'vehicle_id' => $free->first()['id'], 'link_source' => 'auto']);
                        $taken->put("{$type}:{$row->vehicle_id}", true);
                    } else {
                        $row->issue = 'no_match';
                    }
                }

                $row->save();
            }

            // Units no longer in Wialon: keep the row for history, free the vehicle.
            WialonUnit::forCompany($companyId)->whereNotIn('wialon_id', $seen ?: [0])->whereNull('removed_at')
                ->update(['removed_at' => $now, 'vehicle_type' => null, 'vehicle_id' => null, 'link_source' => null, 'issue' => null]);
        });

        return $this->summary($companyId, $codes);
    }

    public function summary(int $companyId, array $codes): array
    {
        $live = WialonUnit::forCompany($companyId)->whereNull('removed_at');
        $inScope = (clone $live)->whereIn('code', array_keys($codes) ?: ['']);

        return [
            'units'     => (clone $live)->count(),
            'in_scope'  => (clone $inScope)->count(),
            'linked'    => (clone $live)->whereNotNull('vehicle_id')->count(),
            'unmatched' => (clone $inScope)->whereNull('vehicle_id')->count(),
            'flagged'   => (clone $live)->whereNotNull('issue')->count(),
        ];
    }

    /**
     * "tm 188", "TM-188", "TM-0188" -> "TM-188"; "tm-142-mas" -> "TM-142-MAS"
     * (a different vehicle); other names: letters and digits only.
     */
    public static function nameKey(?string $name): string
    {
        $n = strtoupper(trim((string) $name));
        if (preg_match('/^([A-Z]+)[\s\-_\/.]*0*(\d+)(.*)$/', $n, $m)) {
            $rest = preg_replace('/[^A-Z0-9]/', '', $m[3]);

            return $m[1] . '-' . $m[2] . ($rest !== '' ? '-' . $rest : '');
        }

        return preg_replace('/[^A-Z0-9]/', '', $n);
    }

    /** name key => vehicle, only where the name is used once (a name that is not unique is never guessed). */
    public static function uniqueByNameKey(Collection $vehicles, string $column): Collection
    {
        return $vehicles->groupBy(fn ($v) => self::nameKey((string) $v->{$column}))
            ->filter(fn ($g, $key) => $key !== '' && $g->count() === 1)->map(fn ($g) => $g->first());
    }

    /** The letters a unit name starts with: "TM 188" -> "TM", "HRCP 001" -> "HRCP". */
    public static function code(?string $name): ?string
    {
        return preg_match('/^([A-Z]+)/', strtoupper(trim((string) $name)), $m) ? mb_substr($m[1], 0, 20) : null;
    }

    private static function clean(mixed $value, int $max): ?string
    {
        $value = trim(preg_replace('/\s+/', ' ', (string) $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}

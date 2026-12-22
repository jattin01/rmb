<?php

namespace App\Services\Erp;

use App\Models\Customer;
use App\Models\CustomerProject;
use App\Models\ErpCompanyMap;
use App\Models\ErpRecord;
use App\Models\ErpSetting;
use App\Models\ErpStationMap;
use App\Models\Product;
use App\Models\Pump;
use App\Models\TransitMixer;
use Illuminate\Support\Facades\DB;

/**
 * Reads the customers, projects and mixes of RMBG and RMBR from the ERP and keeps them in erp_records, each linked to
 * the customer, project or product here when it is clearly the same one.
 *
 *   - the whole list is read every time (the API has no date filter); a record that comes back changed is updated, and
 *     one that is not in the list any more gets removed_at (it is never deleted);
 *   - nothing in the customers, projects and products tables is changed: the link is what is kept;
 *   - a record is linked by itself only when the match is clear (see match()); the rest waits for a person to link it;
 *   - a record of a company code that is not mapped to a company (Settings > ERP) is kept, and not matched.
 */
class ErpSync
{
    /** For each resource: where the company, code, name and status are in the ERP record. */
    public const RESOURCES = [
        'customers' => ['company' => 'AD_BR_CODE', 'code' => 'SALES_CUS_CUSTOMER_CODE', 'name' => ['SALES_CUS_CUSTOMER_NAME', 'SALES_CUS_CUSTOMER_FULL_NAME'],
            'status' => 'SALES_CUS_CUSTOMER_STATUS', 'deleted' => 'SALES_CUS_DELETESTATUS', 'code_alone' => false],
        'projects'  => ['company' => 'AD_BR_CODE', 'code' => 'SALES_PM_PROJECT_CODE', 'name' => ['SALES_PM_PROJECT_NAME'],
            'status' => 'SALES_PM_PROJECT_STATUS', 'deleted' => 'SALES_PM_DELETESTATUS', 'code_alone' => false],
        // A product code is common across company contexts (RMB, 17 Dec 2026): a mix is identified by all four fields, the
        // three that make its record here (company of the product, product code, contract company) and AD_CM_COMPANY_CODE as
        // its company. Our product codes are the mix codes themselves, so the product code alone is enough to match one
        // of ours, inside the company.
        'mixes'     => ['company' => 'AD_CM_COMPANY_CODE', 'code' => ['PRODUCT_COMPANY_CODE', 'TECH_PM_PRODUCT_CODE', 'CONTRACT_COMPANY'], 'match_code' => 'TECH_PM_PRODUCT_CODE',
            'name' => ['TECH_PM_PRODUCT_DESCRIPTION'], 'status' => 'TECH_PM_STATUS', 'code_alone' => true],
        // Trucks and pumps have no company in the ERP, only station and division codes: the company comes from the station
        // (Settings > ERP), and one of ours is found by the fleet number in the ERP field chosen there.
        'truck-mixers' => ['company' => null, 'code' => 'FA_FAM_ASSET_CODE', 'name' => ['FA_FAM_ASSET_DESCRIPTION'], 'status' => 'FA_FAM_ASSET_STATUS', 'code_alone' => false],
        'pumps'        => ['company' => null, 'code' => 'FA_FAM_ASSET_CODE', 'name' => ['FA_FAM_ASSET_DESCRIPTION'], 'status' => 'FA_FAM_ASSET_STATUS', 'code_alone' => false],
    ];

    /**
     * The current station of a truck or pump: its company is the company of that station. RMB (17 Dec 2026): an asset transfer
     * moves a vehicle between locations, so the allocation is the CURRENT division and station, not the registered ones.
     */
    public const STATION_FIELD = 'SALES_STN_STATION_CODE_CURRENT';
    /** The fleet number drivers and planners use is the TM Code and the TM Reference (RMB): both are compared. */
    public const FLEET_DEFAULT_FIELDS = ['FA_FAM_ASSET_CODE', 'FA_FAM_REF_CODE'];
    /** The ERP fields that may hold the fleet number. */
    public const FLEET_NUMBER_FIELDS = ['FA_FAM_ASSET_CODE', 'FA_FAM_REF_CODE', 'FA_FAM_ASSET_DESCRIPTION', 'FA_FAM_ASSET_ID', 'FA_FAM_PLATENO'];
    /** The company code the records of a resource without companies are kept under. */
    public const NO_COMPANY = 'FLEET';

    private ErpClient $client;
    private ?string $fleetField = null;
    /** @var array<string, array<int, array>> */
    private array $index = [];

    public function __construct(?ErpClient $client = null)
    {
        $this->client = $client ?? new ErpClient();
    }

    /**
     * Reads and records. The result is also saved on the ERP settings as the last sync.
     *
     * @param  array<int,string>|null  $only  resources to read (all three when null)
     * @return array{ok: bool, message: string, resources: array<string, array<string,int>>}
     */
    public function run(ErpSetting $settings, ?array $only = null): array
    {
        $this->fleetField = in_array($settings->fleet_number_field, self::FLEET_NUMBER_FIELDS, true) ? $settings->fleet_number_field : null;
        $resources = array_values(array_intersect(array_keys(self::RESOURCES), $only ?: array_keys(self::RESOURCES)));
        $started = now();
        $summary = [];
        $ok = true;
        $message = '';

        try {
            foreach ($resources as $resource) {
                $summary[$resource] = $this->resource($resource, $started);
            }
            $message = $this->describe($summary);
        } catch (ErpException $e) {
            $ok = false;
            $message = $e->getMessage() . ($summary ? ' Read before that: ' . $this->describe($summary) : '');
        }

        if ($settings->exists) {
            $settings->forceFill(['last_sync_at' => now(), 'last_sync_ok' => $ok, 'last_sync_message' => mb_substr($message, 0, 500)])->save();
        }

        return ['ok' => $ok, 'message' => $message, 'resources' => $summary];
    }

    /** @return array<string,int> */
    private function resource(string $resource, $started): array
    {
        $def = self::RESOURCES[$resource];
        $companyIds = ErpCompanyMap::companyIds();
        $stats = ['read' => 0, 'new' => 0, 'changed' => 0, 'removed' => 0, 'linked' => 0, 'not_chosen' => 0];

        // Records with a company are read one company at a time; trucks and pumps in one read.
        $reads = $def['company'] ? collect((array) config('erp.companies'))->mapWithKeys(fn ($c) => [$c => [$def['company'] => $c]])->all() : [self::NO_COMPANY => []];

        // API v3.0 (22 Dec 2026) answers 400 "Unsupported query parameter" to every filter: the whole list is read once
        // (or an exception: a half-read list must not remove anything) and split by company here.
        $byCompany = null;
        if ($def['company']) {
            $byCompany = [];
            foreach ($this->client->all($resource) as $row) {
                $byCompany[(string) ($row[$def['company']] ?? '')][] = $row;
            }
        }

        foreach ($reads as $erpCompany => $filter) {
            $known = ErpRecord::where('resource', $resource)->where('erp_company_code', $erpCompany)->get()->keyBy('erp_code');
            $seen = [];

            foreach ($byCompany !== null ? ($byCompany[$erpCompany] ?? []) : $this->client->all($resource, $filter) as $row) {
                $code = $this->code($row, $def);
                if ($code === '') {
                    continue;
                }
                $stats['read']++;
                $hash = sha1(json_encode($row));
                $name = $this->name($row, $def);
                $status = isset($row[$def['status']]) ? mb_substr((string) $row[$def['status']], 0, 100) : null;
                $record = $known->get($code);
                if (! $record) {
                    $record = ErpRecord::create(['resource' => $resource, 'erp_company_code' => $erpCompany, 'erp_code' => $code, 'name' => $name, 'erp_status' => $status,
                        'data' => $row, 'data_hash' => $hash, 'first_seen_at' => $started, 'last_seen_at' => $started]);
                    $known->put($code, $record);
                    $stats['new']++;
                } elseif ($record->data_hash !== $hash || $record->removed_at) {
                    $record->fill(['name' => $name, 'erp_status' => $status, 'data' => $row, 'data_hash' => $hash, 'removed_at' => null])->save();
                    $stats['changed']++;
                }
                $seen[] = $record->id;
            }

            foreach (array_chunk($seen, 500) as $ids) {
                ErpRecord::whereIn('id', $ids)->update(['last_seen_at' => $started]);
            }
            // Live records of this company that were not in the list that was just read in full.
            $gone = array_diff(ErpRecord::where('resource', $resource)->where('erp_company_code', $erpCompany)->whereNull('removed_at')->pluck('id')->all(), $seen);
            foreach (array_chunk($gone, 500) as $ids) {
                $stats['removed'] += ErpRecord::whereIn('id', $ids)->update(['removed_at' => now()]);
            }

            $stats['linked'] += $def['company']
                ? $this->link($resource, $erpCompany, $companyIds[$erpCompany] ?? null, $stats['not_chosen'])
                : $this->linkFleet($resource, $stats['not_chosen']);
        }

        return $stats;
    }

    /** Links the live records of one company that have no link yet. Returns how many it linked. */
    private function link(string $resource, string $erpCompany, ?int $companyId, int &$notChosen): int
    {
        $records = ErpRecord::where('resource', $resource)->where('erp_company_code', $erpCompany)->live()->unlinked()->get();
        if ($records->isEmpty()) {
            return 0;
        }
        if (! $companyId) {
            $notChosen += $records->count();
            ErpRecord::whereIn('id', $records->pluck('id'))->update(['issue' => 'company_not_chosen']);

            return 0;
        }

        [$type] = ErpRecord::LOCAL[$resource];
        $def = self::RESOURCES[$resource];
        $taken = ErpRecord::where('resource', $resource)->where('erp_company_code', $erpCompany)->whereNotNull('local_id')->live()->pluck('local_id')->flip()->all();
        $linked = 0;
        foreach ($records as $record) {
            [$localId, $issue] = $this->match($resource, $def, $record, $companyId, $taken);
            if ($localId) {
                $record->forceFill(['local_type' => $type, 'local_id' => $localId, 'link_source' => 'auto', 'issue' => null])->save();
                $taken[$localId] = true;
                $linked++;
            } elseif ($record->issue !== $issue) {
                $record->forceFill(['issue' => $issue])->save();
            }
        }

        return $linked;
    }

    /**
     * The one record here this ERP record is, or why it is not linked.
     *   - the code and the name both agree: linked;
     *   - only the name agrees and it is the only one with that name: linked (our customer codes are not the ERP's);
     *   - for mixes the code alone is enough;
     *   - the code agrees but the name does not (customers, projects): left for a person (code_name_differ);
     *   - more than one candidate, or the candidate is already linked to another record of this company: ambiguous.
     *
     * @return array{0: ?int, 1: ?string}
     */
    private function match(string $resource, array $def, ErpRecord $record, int $companyId, array $taken): array
    {
        $rows = $this->candidates($resource, $companyId);
        $code = $this->key((string) (isset($def['match_code']) ? ($record->data[$def['match_code']] ?? '') : $record->erp_code));
        $name = $this->key((string) $record->name);
        $byCode = array_keys(array_filter($rows, fn ($r) => $code !== '' && $r['code'] === $code));
        $byName = array_keys(array_filter($rows, fn ($r) => $name !== '' && $r['name'] === $name));
        $both = array_values(array_intersect($byCode, $byName));

        $pick = function (array $ids) use ($rows, $taken, $resource, $record) {
            if (count($ids) !== 1 || isset($taken[$ids[0]])) {
                return [null, 'ambiguous'];
            }
            // A customer that has no company here could be either company's: not by name alone when the other company has one with the same name.
            if ($resource === 'customers' && ($rows[$ids[0]]['companyless'] ?? false)
                && ErpRecord::where('resource', 'customers')->live()->where('erp_company_code', '!=', $record->erp_company_code)->whereRaw('LOWER(name) = ?', [mb_strtolower((string) $record->name)])->exists()) {
                return [null, 'ambiguous'];
            }

            return [$ids[0], null];
        };

        if ($both) {
            return $pick($both);
        }
        if ($def['code_alone'] && $byCode) {
            return $pick($byCode);
        }
        if ($byName) {
            return $pick($byName);
        }

        return [null, $byCode ? 'code_name_differ' : null];
    }

    /**
     * Links the trucks or pumps that have no link yet. The company is the company of the record's current station
     * (Settings > ERP); without a company chosen for the station nothing is linked and the issue says so. The fleet number is
     * the TM Code and the TM Reference (both are compared), or the one ERP field chosen in Settings. A unit that is already
     * linked and has been transferred to a station of another company keeps its link and is flagged (moved_company): a person
     * decides. Returns how many it linked.
     */
    private function linkFleet(string $resource, int &$notChosen): int
    {
        [$type, $model] = ErpRecord::LOCAL[$resource];
        $stations = ErpStationMap::companyIds();
        $station = fn (ErpRecord $r) => trim((string) ($r->data[self::STATION_FIELD] ?? ''));

        $records = ErpRecord::where('resource', $resource)->live()->unlinked()->get();
        $taken = ErpRecord::where('resource', $resource)->whereNotNull('local_id')->live()->pluck('local_id')->flip()->all();
        $linked = 0;
        foreach ($records as $record) {
            $companyId = $stations[$station($record)] ?? null;
            $localId = null;
            if (! $companyId) {
                $issue = 'station_not_mapped';
                $notChosen++;
            } else {
                [$localId, $issue] = $this->matchFleet($record, $companyId, $taken);
            }
            if ($localId) {
                $record->forceFill(['local_type' => $type, 'local_id' => $localId, 'link_source' => 'auto', 'issue' => null])->save();
                $taken[$localId] = true;
                $linked++;
            } elseif ($record->issue !== $issue) {
                $record->forceFill(['issue' => $issue])->save();
            }
        }

        // Transfers: a linked unit whose current station now belongs to another company than the truck or pump it is linked to.
        $linkedRecords = ErpRecord::where('resource', $resource)->live()->whereNotNull('local_id')->get();
        $companyOf = $model::withoutGlobalScopes()->whereIn('id', $linkedRecords->pluck('local_id'))->pluck('group_company_id', 'id');
        foreach ($linkedRecords as $record) {
            $now = $stations[$station($record)] ?? null;
            $moved = $now !== null && (int) ($companyOf[$record->local_id] ?? 0) !== (int) $now;
            if ($moved && $record->issue !== 'moved_company') {
                $record->forceFill(['issue' => 'moved_company'])->save();
            } elseif (! $moved && $record->issue === 'moved_company') {
                $record->forceFill(['issue' => null])->save();
            }
        }

        return $linked;
    }

    /** @return array{0: ?int, 1: ?string} the one truck or pump of the company with this fleet number, or why not */
    private function matchFleet(ErpRecord $record, int $companyId, array $taken): array
    {
        $fields = $this->fleetField ? [$this->fleetField] : self::FLEET_DEFAULT_FIELDS;
        $numbers = array_values(array_filter(array_map(fn ($f) => $this->key((string) ($record->data[$f] ?? '')), $fields)));
        if (! $numbers) {
            return [null, null];
        }
        $ids = array_keys(array_filter($this->candidates($record->resource, $companyId), fn ($r) => in_array($r['name'], $numbers, true)));

        return count($ids) === 1 && ! isset($taken[$ids[0]]) ? [$ids[0], null] : [null, $ids ? 'ambiguous' : null];
    }

    /** id => [code, name] (normalised) of what a record of this resource and company can be linked to. */
    private function candidates(string $resource, int $companyId): array
    {
        $cacheKey = $resource . ':' . $companyId;
        if (isset($this->index[$cacheKey])) {
            return $this->index[$cacheKey];
        }

        $rows = [];
        if ($resource === 'customers') {
            $byCompany = DB::table('customer_group_companies')->whereNull('deleted_at')->get(['customer_id', 'group_company_id'])->groupBy('customer_id');
            foreach (Customer::query()->get(['id', 'code', 'name']) as $c) {
                $companies = $byCompany->get($c->id, collect())->pluck('group_company_id');
                // A customer with no company at all can be any company's.
                if ($companies->isEmpty() || $companies->contains($companyId)) {
                    $rows[$c->id] = ['code' => $this->key((string) $c->code), 'name' => $this->key((string) $c->name), 'companyless' => $companies->isEmpty()];
                }
            }
        } elseif ($resource === 'projects') {
            foreach (CustomerProject::query()->get(['id', 'code', 'name']) as $p) {
                $rows[$p->id] = ['code' => $this->key((string) $p->code), 'name' => $this->key((string) $p->name)];
            }
        } elseif ($resource === 'truck-mixers') {
            foreach (TransitMixer::withoutGlobalScopes()->whereNull('deleted_at')->where('group_company_id', $companyId)->get(['id', 'truck_name']) as $t) {
                $rows[$t->id] = ['code' => '', 'name' => $this->key((string) $t->truck_name)];
            }
        } elseif ($resource === 'pumps') {
            foreach (Pump::withoutGlobalScopes()->whereNull('deleted_at')->where('group_company_id', $companyId)->get(['id', 'pump_name']) as $t) {
                $rows[$t->id] = ['code' => '', 'name' => $this->key((string) $t->pump_name)];
            }
        } else {
            foreach (Product::query()->where('group_company_id', $companyId)->get(['id', 'code', 'name']) as $p) {
                $rows[$p->id] = ['code' => $this->key((string) $p->code), 'name' => $this->key((string) $p->name)];
            }
        }

        return $this->index[$cacheKey] = $rows;
    }

    /** Upper case, punctuation and repeated spaces dropped: "Al Rawafid  Eng. LLC" = "AL RAWAFID ENG LLC". */
    public function key(string $text): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtoupper($text))));
    }

    /** The record's own code: one field, or the fields that together identify it, joined with | (empty when its main code is missing). */
    private function code(array $row, array $def): string
    {
        if (! is_array($def['code'])) {
            return trim((string) ($row[$def['code']] ?? ''));
        }
        if (trim((string) ($row[$def['match_code']] ?? '')) === '') {
            return '';
        }

        return implode('|', array_map(fn ($field) => trim((string) ($row[$field] ?? '')), $def['code']));
    }

    private function name(array $row, array $def): ?string
    {
        foreach ($def['name'] as $field) {
            if (filled($row[$field] ?? null)) {
                return mb_substr(trim((string) $row[$field]), 0, 255);
            }
        }

        return null;
    }

    private function describe(array $summary): string
    {
        return collect($summary)->map(fn ($s, $resource) => "{$resource}: {$s['read']} read, {$s['new']} new, {$s['changed']} changed, {$s['removed']} gone, {$s['linked']} linked")
            ->implode('; ') . '.';
    }
}

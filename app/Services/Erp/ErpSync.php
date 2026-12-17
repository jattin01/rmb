<?php

namespace App\Services\Erp;

use App\Models\Customer;
use App\Models\CustomerProject;
use App\Models\ErpCompanyMap;
use App\Models\ErpRecord;
use App\Models\ErpSetting;
use App\Models\Product;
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
            'status' => 'SALES_CUS_CUSTOMER_STATUS', 'code_alone' => false],
        'projects'  => ['company' => 'AD_BR_CODE', 'code' => 'SALES_PM_PROJECT_CODE', 'name' => ['SALES_PM_PROJECT_NAME'],
            'status' => 'SALES_PM_PROJECT_STATUS', 'code_alone' => false],
        // A product code is common across company contexts (RMB, 17 Dec 2026): a mix is identified by all four fields, the
        // three that make its record here (company of the product, product code, contract company) and AD_CM_COMPANY_CODE as
        // its company. Our product codes are the mix codes themselves, so the product code alone is enough to match one
        // of ours, inside the company.
        'mixes'     => ['company' => 'AD_CM_COMPANY_CODE', 'code' => ['PRODUCT_COMPANY_CODE', 'TECH_PM_PRODUCT_CODE', 'CONTRACT_COMPANY'], 'match_code' => 'TECH_PM_PRODUCT_CODE',
            'name' => ['TECH_PM_PRODUCT_DESCRIPTION'], 'status' => 'TECH_PM_STATUS', 'code_alone' => true],
    ];

    private ErpClient $client;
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

        foreach ((array) config('erp.companies') as $erpCompany) {
            $known = ErpRecord::where('resource', $resource)->where('erp_company_code', $erpCompany)->get()->keyBy('erp_code');
            $seen = [];

            // The whole list of this company, or an exception: a half-read list must not remove anything.
            foreach ($this->client->all($resource, [$def['company'] => $erpCompany]) as $row) {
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

            $companyId = $companyIds[$erpCompany] ?? null;
            $stats['linked'] += $this->link($resource, $erpCompany, $companyId, $stats['not_chosen']);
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

        $pick = fn (array $ids) => count($ids) === 1 && ! isset($taken[$ids[0]]) ? [$ids[0], null] : [null, 'ambiguous'];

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
                    $rows[$c->id] = ['code' => $this->key((string) $c->code), 'name' => $this->key((string) $c->name)];
                }
            }
        } elseif ($resource === 'projects') {
            foreach (CustomerProject::query()->get(['id', 'code', 'name']) as $p) {
                $rows[$p->id] = ['code' => $this->key((string) $p->code), 'name' => $this->key((string) $p->name)];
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

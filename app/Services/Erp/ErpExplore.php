<?php

namespace App\Services\Erp;

use App\Models\Customer;
use App\Models\CustomerProject;
use App\Models\Product;
use App\Models\Pump;
use App\Models\TransitMixer;

/**
 * A read-only look at what the ERP really gives, for the day the key arrives (php artisan erp:explore): how many records per
 * company, which status values and delete flags, the stations and divisions of trucks and pumps, how many project contacts
 * have a mobile number, how the mixes are spread over company contexts, how many records match ours, and whether the API
 * can give only the changed records. It writes nothing here and sends nothing to the ERP.
 */
class ErpExplore
{
    private ErpSync $sync;

    public function __construct(private ErpClient $client)
    {
        $this->sync = new ErpSync($client);
    }

    /** @return array<string, array<int, string>> title => lines */
    public function run(): array
    {
        $data = [];
        foreach (['customers', 'projects', 'mixes', 'truck-mixers', 'pumps'] as $resource) {
            $data[$resource] = iterator_to_array($this->client->all($resource), false);
        }
        $out = [];

        // Records.
        $lines = [];
        foreach ($data as $resource => $rows) {
            $company = ErpSync::RESOURCES[$resource]['company'] ?? null;
            $by = $company ? $this->countBy($rows, $company) : [];
            $lines[] = sprintf('%-13s %6d%s', $resource, count($rows), $by ? '   (' . $this->inline($by) . ')' : '');
        }
        foreach (['sales-orders', 'delivery-notes', 'pump-movements'] as $resource) {
            $p = $this->client->page($resource, [], 1);
            $lines[] = sprintf('%-13s %6d   (not read by this app yet)', $resource, (int) ($p['total'] ?? 0));
        }
        $out['Records'] = $lines;

        // Status values and delete flags.
        $lines = [];
        foreach ([['customers', 'SALES_CUS_CUSTOMER_STATUS', 'SALES_CUS_DELETESTATUS'], ['projects', 'SALES_PM_PROJECT_STATUS', 'SALES_PM_DELETESTATUS'],
            ['mixes', 'TECH_PM_STATUS', null], ['truck-mixers', 'FA_FAM_ASSET_STATUS', null], ['pumps', 'FA_FAM_ASSET_STATUS', null]] as [$resource, $status, $deleted]) {
            $lines[] = $resource . ': ' . $status . ' ' . $this->inline($this->countBy($data[$resource], $status))
                . ($deleted ? ' | ' . $deleted . ' ' . $this->inline($this->countBy($data[$resource], $deleted)) : '');
        }
        $out['Status and delete flags (RMB: ACTIVE / INACTIVE / BLOCKED, delete 0 = available, 1 = deleted)'] = $lines;

        // Trucks and pumps: where they are.
        $lines = [];
        foreach (['truck-mixers', 'pumps'] as $resource) {
            $rows = $data[$resource];
            $moved = count(array_filter($rows, fn ($r) => ($r['SALES_STN_STATION_CODE'] ?? null) !== ($r['SALES_STN_STATION_CODE_CURRENT'] ?? null)));
            $lines[] = $resource . ': current station ' . $this->inline($this->countBy($rows, 'SALES_STN_STATION_CODE_CURRENT'));
            $lines[] = '    current division ' . $this->inline($this->countBy($rows, 'DIVISION_CODE_CURRENT')) . ' | transferred (current station is not the registered one): ' . $moved;
        }
        $out['Stations and divisions: give each station its company in Settings > ERP'] = $lines;

        // Contacts.
        $projects = $data['projects'];
        $filled = fn (string $f) => count(array_filter($projects, fn ($r) => filled($r[$f] ?? null)));
        $out['Project contacts (the customer app login uses the mobile saved on our customer, not the ERP)'] = [
            sprintf('of %d projects: SALES_PM_MOBNO_1 filled %d, SALES_PM_TELNO_1 %d, SALES_PM_CONTACT_1 %d', count($projects), $filled('SALES_PM_MOBNO_1'), $filled('SALES_PM_TELNO_1'), $filled('SALES_PM_CONTACT_1')),
        ];

        // Mixes.
        $mixes = $data['mixes'];
        $contexts = [];
        foreach ($mixes as $m) {
            $contexts[(string) ($m['TECH_PM_PRODUCT_CODE'] ?? '')][] = ($m['PRODUCT_COMPANY_CODE'] ?? '-') . '/' . ($m['CONTRACT_COMPANY'] ?? '-') . '/' . ($m['AD_CM_COMPANY_CODE'] ?? '-');
        }
        $shared = count(array_filter($contexts, fn ($c) => count(array_unique($c)) > 1));
        $out['Mixes'] = [sprintf('%d mix records, %d product codes, %d product codes in more than one company context', count($mixes), count($contexts), $shared)];

        // What matches ours.
        $local = fn ($rows, $f) => collect($rows)->map(fn ($r) => $this->sync->key((string) $r->$f))->filter()->flip();
        $customers = $local(Customer::query()->get(['name']), 'name');
        $projectsOurs = $local(CustomerProject::query()->get(['name']), 'name');
        $products = $local(Product::query()->get(['code']), 'code');
        $trucks = $local(TransitMixer::withoutGlobalScopes()->whereNull('deleted_at')->get(['truck_name']), 'truck_name');
        $pumps = $local(Pump::withoutGlobalScopes()->whereNull('deleted_at')->get(['pump_name']), 'pump_name');
        $hit = fn (array $rows, array $fields, $ours) => count(array_filter($rows, fn ($r) => collect($fields)->contains(fn ($f) => $ours->has($this->sync->key((string) ($r[$f] ?? ''))))));
        $out['How many ERP records match one of ours (any company: the link itself also needs the company)'] = [
            sprintf('customers by name: %d of %d', $hit($data['customers'], ['SALES_CUS_CUSTOMER_NAME', 'SALES_CUS_CUSTOMER_FULL_NAME'], $customers), count($data['customers'])),
            sprintf('projects by name: %d of %d', $hit($data['projects'], ['SALES_PM_PROJECT_NAME'], $projectsOurs), count($data['projects'])),
            sprintf('mixes by product code: %d of %d', $hit($data['mixes'], ['TECH_PM_PRODUCT_CODE'], $products), count($data['mixes'])),
            sprintf('trucks by TM Code or TM Reference: %d of %d (ours: %d)', $hit($data['truck-mixers'], ErpSync::FLEET_DEFAULT_FIELDS, $trucks), count($data['truck-mixers']), $trucks->count()),
            sprintf('pumps by TM Code or TM Reference: %d of %d (ours: %d)', $hit($data['pumps'], ErpSync::FLEET_DEFAULT_FIELDS, $pumps), count($data['pumps']), $pumps->count()),
            'what is in the ERP but not matched here is listed on Settings > ERP > records',
        ];

        // Only the changed records: can the API do it?
        $sample = $data['truck-mixers'][0] ?? ($data['customers'][0] ?? []);
        $resource = isset($data['truck-mixers'][0]) ? 'truck-mixers' : 'customers';
        $dateFields = array_values(array_filter(array_keys($sample), fn ($k) => preg_match('/UPDATED|CREATED|MODIF/i', $k) && ! preg_match('/BY$/', $k)));
        $lines = [];
        if (! $dateFields) {
            $lines[] = "No created or updated date field in the {$resource} records: the API cannot give only the changed records of it.";
        }
        foreach (array_slice($dateFields, 0, 2) as $field) {
            $value = $sample[$field] ?? null;
            $equal = $value !== null ? $this->client->probe($resource, [$field => $value, 'limit' => 1])['status'] : null;
            $range = $this->client->probe($resource, [$field . '_FROM' => $value ?? '2026-01-01', 'limit' => 1])['status'];
            $lines[] = sprintf('%s: equality filter -> %s; range filter (%s_FROM) -> HTTP %d', $field, $equal === null ? 'no value to try' : 'HTTP ' . $equal, $field, $range);
        }
        $lines[] = 'HTTP 400 on the range filter means only equality works: keep reading the full list (the app does it and updates what changed).';
        $out['Only the changed records (RMB said to use the Updated Date; the API document says equality filters only)'] = $lines;

        return $out;
    }

    /** @return array<string, int> value => count, biggest first */
    private function countBy(array $rows, string $field): array
    {
        $n = [];
        foreach ($rows as $r) {
            $k = array_key_exists($field, $r) ? (($r[$field] === null || $r[$field] === '') ? '(empty)' : (string) $r[$field]) : '(no such field)';
            $n[$k] = ($n[$k] ?? 0) + 1;
        }
        arsort($n);

        return $n;
    }

    private function inline(array $counts): string
    {
        return implode(', ', array_map(fn ($k, $v) => "{$k} {$v}", array_keys(array_slice($counts, 0, 12, true)), array_slice($counts, 0, 12, true))) . (count($counts) > 12 ? ', ...' : '');
    }
}

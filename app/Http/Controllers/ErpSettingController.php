<?php

namespace App\Http\Controllers;

use App\Helpers\ConstantHelper;
use App\Models\ErpCompanyMap;
use App\Models\ErpRecord;
use App\Models\ErpSetting;
use App\Models\ErpStationMap;
use App\Models\CompanyLocation;
use App\Models\GroupCompany;
use App\Services\Erp\ErpClient;
use App\Services\Erp\ErpException;
use App\Services\Erp\ErpSync;
use Illuminate\Http\Request;

/**
 * Settings > ERP: the one connection to RMB's ERP (address and key), which company here each ERP company code (RMBG,
 * RMBR) belongs to, and a test that reads how many records the ERP has. Read-only towards the ERP: nothing is ever sent.
 */
class ErpSettingController extends Controller
{
    /** What the test counts: the data this app takes from the ERP. */
    private const TESTED = ['customers', 'projects', 'mixes', 'truck-mixers', 'pumps'];

    /** The companies the user may manage. */
    private function companies()
    {
        $ids = auth()->user()->access_rights->pluck('group_company_id');

        return GroupCompany::select('id', 'comp_name')->whereIn('id', $ids)->where('status', ConstantHelper::ACTIVE)->orderBy('comp_name')->get();
    }

    public function edit()
    {
        $settings = ErpSetting::current();
        $companies = $this->companies();
        $maps = ErpCompanyMap::query()->pluck('group_company_id', 'erp_company_code')->all();
        $erpCompanies = (array) config('erp.companies');
        $keySource = filled($settings->api_key) ? 'saved' : (filled(config('erp.api_key')) ? 'env' : null);

        $records = ErpRecord::live()->selectRaw('resource, count(*) total, sum(local_id is not null) linked')->groupBy('resource')->get()->keyBy('resource');

        // Trucks and pumps: the stations the ERP gave them (with how many of each), and the values the fleet number could be.
        $fleet = ErpRecord::live()->whereIn('resource', ErpRecord::FLEET)->get(['resource', 'data']);
        $stations = [];
        foreach ($fleet as $r) {
            $code = trim((string) ($r->data[ErpSync::STATION_FIELD] ?? ''));
            if ($code !== '') {
                $stations[$code][$r->resource] = ($stations[$code][$r->resource] ?? 0) + 1;
            }
        }
        ksort($stations);
        $stationMaps = ErpStationMap::query()->get()->keyBy('station_code');
        $fleetFields = ErpSync::FLEET_NUMBER_FIELDS;
        $samples = [];
        foreach ($fleetFields as $field) {
            $samples[$field] = $fleet->where('resource', 'truck-mixers')->map(fn ($r) => trim((string) ($r->data[$field] ?? '')))->filter()->unique()->take(5)->values()->all();
        }
        $locations = CompanyLocation::query()->whereIn('group_company_id', $companies->pluck('id'))->orderBy('location')->get(['id', 'group_company_id', 'location']);

        return view('components.settings.erp.index', compact('settings', 'companies', 'maps', 'erpCompanies', 'keySource', 'records', 'stations', 'stationMaps', 'fleetFields', 'samples', 'locations'));
    }

    public function update(Request $request)
    {
        $codes = (array) config('erp.companies');
        $allowed = $this->companies()->pluck('id')->all();
        $data = $request->validate([
            'api_key'    => ['nullable', 'string', 'max:255'],
            'base_url'   => ['nullable', 'url', 'max:255'],
            'companies'  => ['nullable', 'array'],
            'companies.*' => ['nullable', 'integer', 'in:' . implode(',', $allowed ?: [0])],
            'fleet_number_field' => ['nullable', 'in:' . implode(',', ErpSync::FLEET_NUMBER_FIELDS)],
            'stations'   => ['nullable', 'array'],
            'stations.*.company' => ['nullable', 'integer', 'in:' . implode(',', $allowed ?: [0])],
            'stations.*.plant'   => ['nullable', 'integer'],
        ]);

        $settings = ErpSetting::current();
        $settings->base_url = filled($data['base_url'] ?? null) ? rtrim($data['base_url'], '/') : null;
        $settings->enabled = $request->boolean('enabled');
        $settings->fleet_number_field = $data['fleet_number_field'] ?? null;
        if (filled($data['api_key'] ?? null)) {
            $settings->api_key = trim($data['api_key']);   // a blank key field keeps the saved one
        }
        $settings->save();

        foreach ($codes as $code) {
            $companyId = $data['companies'][$code] ?? null;
            ErpCompanyMap::updateOrCreate(['erp_company_code' => $code], ['group_company_id' => $companyId ? (int) $companyId : null]);
        }

        // The company (and plant) of each station code the fleet came with.
        foreach ((array) ($data['stations'] ?? []) as $station => $choice) {
            if (! preg_match('/^[A-Za-z0-9_\-]{1,15}$/', (string) $station)) {
                continue;
            }
            $companyId = (int) ($choice['company'] ?? 0) ?: null;
            $plantId = (int) ($choice['plant'] ?? 0) ?: null;
            // A plant counts only when it belongs to the company chosen for the station.
            if ($plantId && ! ($companyId && CompanyLocation::query()->whereKey($plantId)->where('group_company_id', $companyId)->exists())) {
                $plantId = null;
            }
            ErpStationMap::updateOrCreate(['station_code' => (string) $station], ['group_company_id' => $companyId, 'company_location_id' => $plantId]);
        }

        return redirect()->route('settings.erp')->with(ConstantHelper::SUCCESS, 'ERP settings saved.');
    }

    private const RESOURCE_TITLES = ['customers' => 'Customers', 'projects' => 'Projects', 'mixes' => 'Mixes', 'truck-mixers' => 'Trucks', 'pumps' => 'Pumps'];
    private const ISSUES = [
        'ambiguous'          => 'More than one match, or the match is already linked to another ERP record',
        'code_name_differ'   => 'The code matches but the name is different',
        'company_not_chosen' => 'The company of this code is not chosen above',
        'station_not_mapped' => 'The station of this unit has no company chosen above',
        'field_not_chosen'   => 'The ERP field with the fleet number is not chosen above',
        'moved_company'      => 'The unit was transferred: its current station belongs to another company than the truck or pump it is linked to',
    ];

    /** What an ERP record of a resource can be linked to here: [id => "Name [code]"]. */
    private function localChoices(string $resource): array
    {
        [, $model, $nameColumn] = ErpRecord::LOCAL[$resource];
        if (in_array($resource, ErpRecord::FLEET, true)) {
            return $model::withoutGlobalScopes()->whereNull('deleted_at')->orderBy($nameColumn)->pluck($nameColumn, 'id')->all();
        }

        return $model::query()->orderBy($nameColumn)->get(['id', $nameColumn . ' as name', 'code'])->mapWithKeys(fn ($r) => [$r->id => trim("{$r->name} [{$r->code}]")])->all();
    }

    /** The records the ERP gave, with what each is linked to: unlinked first, so they can be linked by hand. */
    public function records(Request $request)
    {
        $resource = array_key_exists($request->query('resource'), self::RESOURCE_TITLES) ? $request->query('resource') : 'customers';
        $show = in_array($request->query('show'), ['linked', 'all', 'gone'], true) ? $request->query('show') : 'unlinked';
        $query = ErpRecord::where('resource', $resource)
            ->when($show === 'gone', fn ($q) => $q->whereNotNull('removed_at'), fn ($q) => $q->live())
            ->when($show === 'unlinked', fn ($q) => $q->unlinked())
            ->when($show === 'linked', fn ($q) => $q->whereNotNull('local_id'))
            ->when(filled($request->query('q')), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', '%' . $request->query('q') . '%')->orWhere('erp_code', 'like', '%' . $request->query('q') . '%')))
            ->orderByRaw('local_id is not null')->orderBy('erp_company_code')->orderBy('name');
        $rows = $query->paginate(50)->onEachSide(1)->withQueryString();
        $choices = $this->localChoices($resource);
        [, $model, $nameColumn] = ErpRecord::LOCAL[$resource];
        $linkedNames = $model::withoutGlobalScopes()->whereIn('id', $rows->pluck('local_id')->filter())->pluck($nameColumn, 'id')->all();
        $counts = ErpRecord::where('resource', $resource)->live()->selectRaw('count(*) total, sum(local_id is not null) linked')->first();
        $gone = ErpRecord::where('resource', $resource)->whereNotNull('removed_at')->count();
        $titles = self::RESOURCE_TITLES;
        $issues = self::ISSUES;
        $deleteField = ErpSync::RESOURCES[$resource]['deleted'] ?? null;

        return view('components.settings.erp.records', compact('resource', 'show', 'rows', 'choices', 'linkedNames', 'counts', 'gone', 'titles', 'issues', 'deleteField'));
    }

    /** Links an ERP record to one of ours by hand. The field holds "Name [code] #id" from the list. */
    public function link(Request $request, int $record)
    {
        $erp = ErpRecord::findOrFail($record);
        $data = $request->validate(['local' => ['required', 'string', 'max:400']]);
        $id = preg_match('/#(\d+)\s*$/', $data['local'], $m) ? (int) $m[1] : 0;
        [$type, $model] = ErpRecord::LOCAL[$erp->resource];
        if (! $id || ! $model::withoutGlobalScopes()->whereKey($id)->exists()) {
            return back()->with(ConstantHelper::WARNING, 'Choose one from the list.');
        }
        $erp->forceFill(['local_type' => $type, 'local_id' => $id, 'link_source' => 'manual', 'issue' => null])->save();

        return back()->with(ConstantHelper::SUCCESS, "{$erp->name} linked.");
    }

    public function unlink(int $record)
    {
        $erp = ErpRecord::findOrFail($record);
        // A record a person unlinked is not linked again by the next sync by itself only if the match changes: the issue says why.
        $erp->forceFill(['local_type' => null, 'local_id' => null, 'link_source' => null, 'issue' => null])->save();

        return back()->with(ConstantHelper::SUCCESS, "{$erp->name} unlinked.");
    }

    /** Reads customers, projects and mixes now (the scheduler does it every few hours when reading is switched on). */
    public function sync()
    {
        $settings = ErpSetting::current();
        if (! $settings->exists || ! $settings->hasKey()) {
            return redirect()->route('settings.erp')->with(ConstantHelper::WARNING, 'Save the ERP key first.');
        }
        set_time_limit(0);
        $r = (new ErpSync(ErpClient::forSettings($settings)))->run($settings);

        return redirect()->route('settings.erp')->with($r['ok'] ? ConstantHelper::SUCCESS : ConstantHelper::ERROR, $r['message']);
    }

    /** Reads one record of each resource: shows how many records the ERP has, or why it could not be read. */
    public function test()
    {
        $settings = ErpSetting::current();
        if (! $settings->exists || ! $settings->hasKey()) {
            return redirect()->route('settings.erp')->with(ConstantHelper::WARNING, 'Save the ERP key first.');
        }

        $client = ErpClient::forSettings($settings);
        $counts = [];
        try {
            foreach (self::TESTED as $resource) {
                $counts[$resource] = (int) ($client->page($resource, [], 1)['total'] ?? 0);
            }
            $ok = true;
            $message = 'Connected to the ERP.';
        } catch (ErpException $e) {
            $ok = false;
            $message = $e->getMessage();
        }

        $settings->forceFill([
            'last_test_at' => now(), 'last_test_ok' => $ok, 'last_test_message' => mb_substr($message, 0, 500),
            'last_test_counts' => $ok ? $counts : null,
        ])->save();

        return redirect()->route('settings.erp')->with($ok ? ConstantHelper::SUCCESS : ConstantHelper::ERROR, $message);
    }
}

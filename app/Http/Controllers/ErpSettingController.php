<?php

namespace App\Http\Controllers;

use App\Helpers\ConstantHelper;
use App\Models\ErpCompanyMap;
use App\Models\ErpRecord;
use App\Models\ErpSetting;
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

        return view('components.settings.erp.index', compact('settings', 'companies', 'maps', 'erpCompanies', 'keySource', 'records'));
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
        ]);

        $settings = ErpSetting::current();
        $settings->base_url = filled($data['base_url'] ?? null) ? rtrim($data['base_url'], '/') : null;
        $settings->enabled = $request->boolean('enabled');
        if (filled($data['api_key'] ?? null)) {
            $settings->api_key = trim($data['api_key']);   // a blank key field keeps the saved one
        }
        $settings->save();

        foreach ($codes as $code) {
            $companyId = $data['companies'][$code] ?? null;
            ErpCompanyMap::updateOrCreate(['erp_company_code' => $code], ['group_company_id' => $companyId ? (int) $companyId : null]);
        }

        return redirect()->route('settings.erp')->with(ConstantHelper::SUCCESS, 'ERP settings saved.');
    }

    private const RESOURCE_TITLES = ['customers' => 'Customers', 'projects' => 'Projects', 'mixes' => 'Mixes'];
    private const ISSUES = [
        'ambiguous'          => 'More than one match, or the match is already linked to another ERP record',
        'code_name_differ'   => 'The code matches but the name is different',
        'company_not_chosen' => 'The company of this code is not chosen above',
    ];

    /** What an ERP record of a resource can be linked to here: [id => "Name [code]"]. */
    private function localChoices(string $resource): array
    {
        [, $model] = ErpRecord::LOCAL[$resource];

        return $model::query()->orderBy('name')->get(['id', 'name', 'code'])->mapWithKeys(fn ($r) => [$r->id => trim("{$r->name} [{$r->code}]")])->all();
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
        [, $model] = ErpRecord::LOCAL[$resource];
        $linkedNames = $model::query()->whereIn('id', $rows->pluck('local_id')->filter())->pluck('name', 'id')->all();
        $counts = ErpRecord::where('resource', $resource)->live()->selectRaw('count(*) total, sum(local_id is not null) linked')->first();
        $gone = ErpRecord::where('resource', $resource)->whereNotNull('removed_at')->count();
        $titles = self::RESOURCE_TITLES;
        $issues = self::ISSUES;

        return view('components.settings.erp.records', compact('resource', 'show', 'rows', 'choices', 'linkedNames', 'counts', 'gone', 'titles', 'issues'));
    }

    /** Links an ERP record to one of ours by hand. The field holds "Name [code] #id" from the list. */
    public function link(Request $request, int $record)
    {
        $erp = ErpRecord::findOrFail($record);
        $data = $request->validate(['local' => ['required', 'string', 'max:400']]);
        $id = preg_match('/#(\d+)\s*$/', $data['local'], $m) ? (int) $m[1] : 0;
        [$type, $model] = ErpRecord::LOCAL[$erp->resource];
        if (! $id || ! $model::query()->whereKey($id)->exists()) {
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

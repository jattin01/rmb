<?php

namespace App\Http\Controllers;

use App\Helpers\ConstantHelper;
use App\Models\ErpCompanyMap;
use App\Models\ErpSetting;
use App\Models\GroupCompany;
use App\Services\Erp\ErpClient;
use App\Services\Erp\ErpException;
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

        return view('components.settings.erp.index', compact('settings', 'companies', 'maps', 'erpCompanies', 'keySource'));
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

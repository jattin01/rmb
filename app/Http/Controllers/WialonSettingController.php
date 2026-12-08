<?php

namespace App\Http\Controllers;

use App\Helpers\ConstantHelper;
use App\Models\GroupCompany;
use App\Models\Pump;
use App\Models\TransitMixer;
use App\Models\WialonSetting;
use App\Models\WialonUnit;
use App\Services\Wialon\VehicleSync;
use App\Services\Wialon\WialonClient;
use App\Services\Wialon\WialonException;
use Illuminate\Http\Request;

/**
 * Settings > GPS (Wialon): the company's Wialon token, which unit-name codes are mixers / pumps,
 * and the vehicle list with how each unit is linked (by name) and what needs resolving.
 * Read-only towards Wialon: nothing is ever changed there.
 */
class WialonSettingController extends Controller
{
    /** The companies the user may manage. */
    private function companies()
    {
        $ids = auth()->user()->access_rights->pluck('group_company_id');

        return GroupCompany::select('id', 'comp_name')->whereIn('id', $ids)->where('status', ConstantHelper::ACTIVE)->orderBy('comp_name')->get();
    }

    private function companyId(Request $request): ?int
    {
        $companies = $this->companies();
        $want = (int) $request->input('group_company_id');

        return $companies->contains('id', $want) ? $want : ($companies->first()->id ?? null);
    }

    public function edit(Request $request)
    {
        $companies = $this->companies();
        $companyId = $this->companyId($request);
        if (! $companyId) {
            return redirect()->route('settings.home')->with(ConstantHelper::WARNING, 'No company to set up.');
        }

        $settings = WialonSetting::forCompany($companyId) ?? new WialonSetting(['group_company_id' => $companyId, 'enabled' => false, 'silent_minutes' => 5]);
        $codes = $settings->codeMap();
        $live = WialonUnit::forCompany($companyId)->whereNull('removed_at');
        $summary = (new VehicleSync())->summary($companyId, $codes);

        $show = in_array($request->query('show'), ['issues', 'linked', 'unlinked'], true) ? $request->query('show') : 'all';
        $units = (clone $live)
            ->when($show === 'issues', fn ($q) => $q->whereNotNull('issue'))
            ->when($show === 'linked', fn ($q) => $q->whereNotNull('vehicle_id'))
            ->when($show === 'unlinked', fn ($q) => $q->whereNull('vehicle_id')->whereIn('code', array_keys($codes) ?: ['']))
            ->orderByRaw('issue is null')->orderBy('name')->paginate(50)->onEachSide(1)->withQueryString();

        // Vehicles not linked to any unit yet, for linking a flagged unit by hand.
        $linkedIds = (clone $live)->whereNotNull('vehicle_id')->get(['vehicle_type', 'vehicle_id'])->groupBy('vehicle_type')->map->pluck('vehicle_id');
        $free = [
            'mixer' => TransitMixer::withoutGlobalScopes()->where('group_company_id', $companyId)->whereNull('deleted_at')
                ->whereNotIn('id', $linkedIds['mixer'] ?? [])->orderBy('truck_name')->get(['id', 'truck_name'])->map(fn ($v) => ['id' => $v->id, 'name' => $v->truck_name])->all(),
            'pump'  => Pump::withoutGlobalScopes()->where('group_company_id', $companyId)->whereNull('deleted_at')
                ->whereNotIn('id', $linkedIds['pump'] ?? [])->orderBy('pump_name')->get(['id', 'pump_name'])->map(fn ($v) => ['id' => $v->id, 'name' => $v->pump_name])->all(),
        ];

        // The names of the mixers / pumps the units on this page are linked to.
        $names = [
            'mixer' => TransitMixer::withoutGlobalScopes()->whereIn('id', $units->where('vehicle_type', 'mixer')->pluck('vehicle_id')->filter())->pluck('truck_name', 'id')->all(),
            'pump'  => Pump::withoutGlobalScopes()->whereIn('id', $units->where('vehicle_type', 'pump')->pluck('vehicle_id')->filter())->pluck('pump_name', 'id')->all(),
        ];

        // The codes the company's units start with (TM, CP ...) and what each is.
        $codeCounts = (clone $live)->whereNotNull('code')->selectRaw('code, count(*) n')->groupBy('code')->orderByDesc('n')->pluck('n', 'code')->all();
        foreach (array_keys($settings->codeMap()) as $code) {
            $codeCounts[$code] = $codeCounts[$code] ?? 0;
        }

        return view('components.settings.wialon.index', compact('companies', 'companyId', 'settings', 'codes', 'codeCounts', 'summary', 'units', 'show', 'free', 'names'));
    }

    public function update(Request $request)
    {
        $companyId = $this->companyId($request);
        $data = $request->validate([
            'token'          => ['nullable', 'string', 'max:255'],
            'host'           => ['nullable', 'url', 'max:255'],
            'silent_minutes' => ['required', 'integer', 'min:1', 'max:120'],
            'plant_radius_m' => ['nullable', 'integer', 'min:20', 'max:5000'],
            'site_radius_m'  => ['nullable', 'integer', 'min:20', 'max:5000'],
            'tolerance'      => ['nullable', 'array'],
            'tolerance.*'    => ['nullable', 'integer', 'min:0', 'max:600'],
            'forecast_auto'  => ['nullable', 'in:plan,count'],
            'codes'          => ['nullable', 'array'],
            'codes.*'        => ['nullable', 'in:mixer,pump,ignore'],
        ]);

        $codes = collect($data['codes'] ?? [])->filter(fn ($v) => in_array($v, ['mixer', 'pump'], true))
            ->mapWithKeys(fn ($v, $code) => [strtoupper(preg_replace('/[^A-Za-z]/', '', (string) $code)) => $v])->filter(fn ($v, $code) => $code !== '')->all();

        $settings = WialonSetting::forCompany($companyId) ?? new WialonSetting(['group_company_id' => $companyId]);
        $settings->fill([
            'host'           => $data['host'] ?? null,
            'enabled'        => $request->boolean('enabled'),
            'silent_minutes' => (int) $data['silent_minutes'],
            'plant_radius_m' => $data['plant_radius_m'] ?? null,
            'site_radius_m'  => $data['site_radius_m'] ?? null,
            'codes'          => $codes ?: null,
        ]);
        if (config('wialon.auto_stages_enabled')) {
            $settings->fill([
                'auto_stages'    => $request->boolean('auto_stages'),
                'stage_forward'  => $request->boolean('stage_forward'),
                'stage_tolerance' => collect($data['tolerance'] ?? [])->filter(fn ($v, $k) => $v !== null && $v !== '' && in_array($k, \App\Services\Stages\TripStages::STAGES, true))->map(fn ($v) => (int) $v)->all() ?: null,
                'forecast_auto'  => $data['forecast_auto'] ?? 'plan',
            ]);
        }
        if (filled($data['token'] ?? null)) {
            $settings->token = trim($data['token']);   // a blank token field keeps the saved one
        }
        $settings->save();

        return redirect()->route('settings.wialon', ['group_company_id' => $companyId])->with(ConstantHelper::SUCCESS, 'GPS (Wialon) settings saved.');
    }

    /** Logs in with the saved token and out again: shows the Wialon user, or why it failed. */
    public function test(Request $request)
    {
        $companyId = $this->companyId($request);
        $settings = WialonSetting::forCompany($companyId);
        if (! $settings || ! filled($settings->token)) {
            return redirect()->route('settings.wialon', ['group_company_id' => $companyId])->with(ConstantHelper::WARNING, 'Save the Wialon token first.');
        }

        try {
            $user = WialonClient::for($settings)->check()['user'] ?? null;

            return redirect()->route('settings.wialon', ['group_company_id' => $companyId])->with(ConstantHelper::SUCCESS, 'Connected to Wialon' . ($user ? " as {$user}" : '') . '.');
        } catch (WialonException $e) {
            return redirect()->route('settings.wialon', ['group_company_id' => $companyId])->with(ConstantHelper::ERROR, $e->getMessage());
        }
    }

    /** Reads the vehicle list now (the scheduler does it every 15 minutes). */
    public function sync(Request $request)
    {
        $companyId = $this->companyId($request);
        $settings = WialonSetting::forCompany($companyId);
        if (! $settings || ! filled($settings->token)) {
            return redirect()->route('settings.wialon', ['group_company_id' => $companyId])->with(ConstantHelper::WARNING, 'Save the Wialon token first.');
        }
        $r = (new VehicleSync())->syncAndRecord($settings);

        return redirect()->route('settings.wialon', ['group_company_id' => $companyId])->with($r['ok'] ? ConstantHelper::SUCCESS : ConstantHelper::ERROR,
            $r['ok'] ? "{$r['units']} units read: {$r['linked']} linked, {$r['unmatched']} to link, {$r['flagged']} flagged." : $r['message']);
    }

    /** Link a unit to a mixer / pump by hand (a flagged or unmatched unit). */
    public function link(Request $request)
    {
        $unit = $this->unit($request->route('unit'));
        $data = $request->validate(['vehicle' => ['required', 'string']]);
        [$type, $id] = array_pad(explode(':', $data['vehicle'], 2), 2, null);
        $model = ['mixer' => TransitMixer::class, 'pump' => Pump::class][$type] ?? null;
        $vehicle = $model && ctype_digit((string) $id)
            ? $model::withoutGlobalScopes()->where('group_company_id', $unit->group_company_id)->whereNull('deleted_at')->find((int) $id) : null;
        if (! $vehicle) {
            return back()->with(ConstantHelper::WARNING, 'Choose a mixer or pump of this company.');
        }
        $taken = WialonUnit::forCompany($unit->group_company_id)->whereNull('removed_at')->where('vehicle_type', $type)->where('vehicle_id', $vehicle->id)->where('id', '!=', $unit->id)->exists();
        if ($taken) {
            return back()->with(ConstantHelper::WARNING, 'That vehicle is already linked to another unit.');
        }
        $unit->forceFill(['vehicle_type' => $type, 'vehicle_id' => $vehicle->id, 'link_source' => 'manual', 'issue' => null])->save();

        return back()->with(ConstantHelper::SUCCESS, "{$unit->name} linked.");
    }

    public function unlink(Request $request)
    {
        $unit = $this->unit($request->route('unit'));
        $unit->forceFill(['vehicle_type' => null, 'vehicle_id' => null, 'link_source' => 'unlinked', 'issue' => null])->save();

        return back()->with(ConstantHelper::SUCCESS, "{$unit->name} unlinked.");
    }

    private function unit($id): WialonUnit
    {
        return WialonUnit::whereIn('group_company_id', $this->companies()->pluck('id'))->findOrFail((int) $id);
    }
}

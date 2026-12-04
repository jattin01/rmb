@extends('layouts.auth.app')
@section('content')
    <style>
        .wl-section { margin-top: 1.5rem; }
        .wl-title { font-size: 16px; font-weight: 600; margin: 0 0 .25rem; }
        .wl-sub { font-size: 12.5px; color: #8a8a8a; margin: 0 0 1.25rem; line-height: 1.5; }
        .wl-row { margin-bottom: 1.1rem; }
        .wl-hint { display: block; margin-top: .4rem; font-size: 12px; color: #8a8a8a; line-height: 1.4; }
        .wl-check { display: flex; align-items: flex-start; gap: .65rem; margin: 0; cursor: pointer; }
        .wl-check input { margin-top: .3rem; flex: none; }
        .wl-actions { display: flex; flex-wrap: wrap; gap: .75rem; align-items: center; margin-top: 1.75rem; }
        .wl-actions .btn { margin: 0; }
        .wl-last { margin-top: 1rem; font-size: 12.5px; }
        .wl-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: .75rem; margin-bottom: 1.25rem; }
        .wl-stat { background: #F3F3F1; border-radius: 12px; padding: .8rem 1rem; }
        .wl-stat b { display: block; font-size: 22px; line-height: 1.2; }
        .wl-stat span { font-size: 12px; color: #6f6f6f; }
        .wl-stat.bad b { color: #d6293e; }
        .wl-pills { display: flex; flex-wrap: wrap; gap: .5rem; margin-bottom: 1.25rem; }
        .wl-pill { display: inline-block; padding: .35rem .9rem; border-radius: 999px; border: 1px solid #dcdcd8; font-size: 13px; color: #444; text-decoration: none !important; background: #fff; }
        .wl-pill.on { background: #0f9d74; border-color: #0f9d74; color: #fff; }
        .wl-codes { max-width: 460px; }
        .wl-codes td { vertical-align: middle; padding: .35rem .5rem .35rem 0; border: 0; }
        .wl-unit-actions form { margin: 0; }
        .wl-unit-actions .form-control { min-width: 170px; max-width: 220px; }
        .wl-issue { color: #d6293e; font-size: 12px; margin-top: .2rem; }
        .wl-table td { vertical-align: middle; padding-top: .6rem; padding-bottom: .6rem; }
    </style>

    <section class="content">
        <div class="container-fluid">
            <div class="px-sm-4">
                <div class="row mt-0 mt-sm-3 align-items-center justify-content-between">
                    <div class="col-md-8 col-8 mb-sm-0 mb-2">
                        <div class="top-head">
                            <h1>GPS (Wialon)</h1>
                            <h6><span class="active">Settings</span> <i class="fa fa-angle-right" aria-hidden="true"></i> GPS (Wialon)</h6>
                        </div>
                    </div>
                    <div class="col-md-3 col-4 text-right">
                        <a href="{{ route('settings.home') }}" class="btn back-btn">Back</a>
                    </div>
                </div>

                {{-- Connection --}}
                <div class="batching-plantaddbox mt-sm-4 mt-3">
                    <div class="row justify-content-center py-sm-4 py-3">
                        <div class="col-md-8 col-11">
                            <p class="wl-title">Connection</p>
                            <p class="wl-sub">A read-only link to your Wialon account. The Optimizer reads the vehicle list and the positions; it never changes anything in Wialon.</p>

                            @if ($errors->any())
                                <div class="alert alert-danger">{{ $errors->first() }}</div>
                            @endif

                            @if ($companies->count() > 1)
                                <form method="GET" class="wl-row">
                                    <label class="plant-label">Company</label>
                                    <select name="group_company_id" class="form-control new-select" onchange="this.form.submit()">
                                        @foreach ($companies as $company)
                                            <option value="{{ $company->id }}" @selected($company->id == $companyId)>{{ $company->comp_name }}</option>
                                        @endforeach
                                    </select>
                                </form>
                            @endif

                            <form method="POST" action="{{ route('settings.wialon.update') }}">
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="group_company_id" value="{{ $companyId }}">

                                <div class="wl-row">
                                    <label class="plant-label">Wialon token</label>
                                    <input type="password" name="token" class="form-control" autocomplete="off"
                                        placeholder="{{ filled($settings->token) ? 'Saved. Leave empty to keep it.' : 'Paste the token' }}">
                                    <span class="wl-hint">Stored encrypted, only on the server. It is never shown again.</span>
                                </div>

                                <div class="wl-row">
                                    <label class="plant-label">Wialon server</label>
                                    <input type="text" name="host" class="form-control" value="{{ old('host', $settings->host) }}" placeholder="Leave empty for Wialon Hosting">
                                </div>

                                <div class="wl-row">
                                    <label class="plant-label">GPS silent after (minutes)</label>
                                    <input type="number" name="silent_minutes" min="1" max="120" class="form-control" style="max-width: 160px;" value="{{ old('silent_minutes', $settings->silent_minutes ?: 5) }}">
                                    <span class="wl-hint">A vehicle with no new position for this long is shown as not live.</span>
                                </div>

                                <div class="wl-row">
                                    <div class="custom-control custom-checkbox">
                                        <input type="checkbox" class="custom-control-input" id="wialonEnabled" name="enabled" value="1" @checked(old('enabled', $settings->enabled))>
                                        <label class="custom-control-label" for="wialonEnabled">Read from Wialon</label>
                                    </div>
                                    <span class="wl-hint" style="padding-left: 1.5rem;">The vehicle list every 15 minutes, and the positions of the vehicles on live trips every 30 seconds.</span>
                                </div>

                                <div class="wl-section">
                                    <p class="wl-title">Stages from GPS</p>
                                    <p class="wl-sub">When on, a truck's stage changes by itself: Plant QC ends and On the way starts when it leaves the plant, Site QC starts when it reaches the site, Return starts when it leaves the site, and the trip ends when it is back at the plant. Inspection and pouring are always entered by Dispatch. A stage already recorded is never changed by GPS.</p>
                                    <div class="wl-row">
                                        <div class="custom-control custom-checkbox">
                                            <input type="checkbox" class="custom-control-input" id="autoStages" name="auto_stages" value="1" @checked(old('auto_stages', $settings->auto_stages))>
                                            <label class="custom-control-label" for="autoStages">Change stages from the GPS position</label>
                                        </div>
                                    </div>
                                    <div class="wl-row">
                                        <label class="plant-label">Default plant radius (metres)</label>
                                        <input type="number" name="plant_radius_m" min="20" max="5000" class="form-control" style="max-width: 160px;" value="{{ old('plant_radius_m', $settings->plant_radius_m) }}" placeholder="{{ config('wialon.stages.plant_radius_m') }}">
                                        <span class="wl-hint">Used for a plant with no radius of its own. Each plant can have its own radius in Settings &gt; Company locations.</span>
                                    </div>
                                    <div class="wl-row">
                                        <label class="plant-label">Default site radius (metres)</label>
                                        <input type="number" name="site_radius_m" min="20" max="5000" class="form-control" style="max-width: 160px;" value="{{ old('site_radius_m', $settings->site_radius_m) }}" placeholder="{{ config('wialon.stages.site_radius_m') }}">
                                        <span class="wl-hint">Used for a project site with no radius of its own. Each site can have its own radius on its project page.</span>
                                    </div>
                                </div>

                                <div class="wl-section">
                                    <p class="wl-title">Unit name codes</p>
                                    <p class="wl-sub">What each code at the start of a Wialon unit name is. Units with an ignored code are not linked.</p>
                                    <table class="table wl-codes">
                                        <tbody>
                                            @foreach ($codeCounts as $code => $n)
                                                @php($now = $codes[$code] ?? 'ignore')
                                                <tr>
                                                    <td style="width: 45%;"><strong>{{ $code }}</strong> <span class="text-muted">· {{ $n }} {{ $n == 1 ? 'unit' : 'units' }}</span></td>
                                                    <td>
                                                        <select name="codes[{{ $code }}]" class="form-control new-select">
                                                            <option value="ignore" @selected($now === 'ignore')>Ignore</option>
                                                            <option value="mixer" @selected($now === 'mixer')>Mixer</option>
                                                            <option value="pump" @selected($now === 'pump')>Pump</option>
                                                        </select>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>

                                <div class="wl-actions">
                                    <button type="submit" class="btn btn-success">Save</button>
                                    <button type="submit" form="wialonTestForm" class="btn export-btn">Test connection</button>
                                    <button type="submit" form="wialonSyncForm" class="btn export-btn">Read vehicles now</button>
                                </div>
                            </form>
                            <form id="wialonTestForm" method="POST" action="{{ route('settings.wialon.test') }}">@csrf<input type="hidden" name="group_company_id" value="{{ $companyId }}"></form>
                            <form id="wialonSyncForm" method="POST" action="{{ route('settings.wialon.sync') }}">@csrf<input type="hidden" name="group_company_id" value="{{ $companyId }}"></form>

                            @if ($settings->last_sync_at)
                                <p class="wl-last {{ $settings->last_sync_ok ? 'text-muted' : 'text-danger' }}">
                                    Last read {{ $settings->last_sync_at->diffForHumans() }}: {{ $settings->last_sync_message }}
                                </p>
                            @endif
                        </div>
                    </div>
                </div>

                {{-- Vehicles --}}
                <div class="wl-section mb-5">
                    <p class="wl-title">Vehicles</p>
                    <p class="wl-sub">A unit is linked to the mixer or pump with the same name ("TM 188" = "TM-188"). A name that is missing, used twice or changed in Wialon is flagged here and is never guessed.</p>

                    <div class="wl-stats">
                        <div class="wl-stat"><b>{{ $summary['units'] }}</b><span>Units in Wialon</span></div>
                        <div class="wl-stat"><b>{{ $summary['linked'] }}</b><span>Linked</span></div>
                        <div class="wl-stat"><b>{{ $summary['unmatched'] }}</b><span>Not linked</span></div>
                        <div class="wl-stat {{ $summary['flagged'] ? 'bad' : '' }}"><b>{{ $summary['flagged'] }}</b><span>Need resolving</span></div>
                    </div>

                    <div class="wl-pills">
                        @foreach (['all' => 'All', 'issues' => 'Need resolving', 'unlinked' => 'Not linked', 'linked' => 'Linked'] as $key => $label)
                            <a href="{{ route('settings.wialon', ['group_company_id' => $companyId, 'show' => $key]) }}" class="wl-pill {{ $show === $key ? 'on' : '' }}">{{ $label }}</a>
                        @endforeach
                    </div>

                    @php($issues = ['no_match' => 'No mixer or pump has this name', 'duplicate_unit' => 'Two Wialon units have this name', 'duplicate_vehicle' => 'Two vehicles have this name', 'name_changed' => 'The unit was renamed in Wialon'])
                    <div class="table-responsive">
                        <table class="table general-table wl-table">
                            <thead>
                                <tr><th>Wialon unit</th><th>Linked to</th><th>Last position</th><th>Resolve</th></tr>
                            </thead>
                            <tbody>
                                @forelse ($units as $unit)
                                    <tr>
                                        <td>
                                            <strong>{{ $unit->name }}</strong>
                                            @if ($unit->plate)<div class="text-muted small">{{ $unit->plate }}</div>@endif
                                        </td>
                                        <td>
                                            @if ($unit->vehicle_id)
                                                <span class="table-activetext">{{ $names[$unit->vehicle_type][$unit->vehicle_id] ?? ('#' . $unit->vehicle_id) }}</span>
                                                <span class="text-muted small">· {{ $unit->vehicle_type }}, {{ $unit->link_source === 'manual' ? 'by hand' : 'by name' }}</span>
                                            @else
                                                <span class="text-muted">Not linked</span>
                                            @endif
                                            @if ($unit->issue)
                                                <div class="wl-issue">{{ $issues[$unit->issue] ?? $unit->issue }}</div>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($unit->last_position_at)
                                                {{ $unit->last_position_at->format('d M, H:i') }}
                                                <div class="text-muted small">{{ (int) $unit->last_speed }} km/h</div>
                                            @else
                                                <span class="text-muted">-</span>
                                            @endif
                                        </td>
                                        <td class="wl-unit-actions">
                                            @if ($unit->vehicle_id)
                                                <form method="POST" action="{{ route('settings.wialon.unlink', $unit->id) }}">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button class="btn btn-sm export-btn">Unlink</button>
                                                </form>
                                            @else
                                                <form method="POST" action="{{ route('settings.wialon.link', $unit->id) }}" class="d-flex align-items-center" style="gap: .5rem;">
                                                    @csrf
                                                    <select name="vehicle" class="form-control new-select" required>
                                                        <option value="">Link to...</option>
                                                        @foreach (['mixer' => 'Mixers', 'pump' => 'Pumps'] as $type => $label)
                                                            <optgroup label="{{ $label }}">
                                                                @foreach ($free[$type] as $v)
                                                                    <option value="{{ $type }}:{{ $v['id'] }}">{{ $v['name'] }}</option>
                                                                @endforeach
                                                            </optgroup>
                                                        @endforeach
                                                    </select>
                                                    <button class="btn btn-sm btn-success">Link</button>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4"><p class="text-center text-muted my-3">No units yet. Save the token, then choose "Read vehicles now".</p></td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    {{ $units->links() }}
                </div>
            </div>
        </div>
    </section>
@endsection

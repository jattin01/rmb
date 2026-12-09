@extends('layouts.auth.app')
@section('content')
    <style>
        .wl-card { margin-top: 1.5rem; }
        .wl-card .wl-inner { padding: 1.75rem 2rem; }
        .wl-head { margin-bottom: 1.25rem; padding-bottom: 1rem; border-bottom: 1px solid #e6e6e2; }
        .wl-title { font-size: 17px; font-weight: 600; margin: 0 0 .25rem; color: #1d1d1b; }
        .wl-sub { font-size: 13px; color: #8a8a8a; margin: 0; line-height: 1.5; }
        .wl-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 1.25rem 1.5rem; }
        .wl-grid .wl-full { grid-column: 1 / -1; }
        .wl-field .form-control { width: 100%; }
        .wl-hint { display: block; margin-top: .4rem; font-size: 12px; color: #8a8a8a; line-height: 1.4; }
        .wl-toggle { display: flex; align-items: flex-start; gap: .85rem; margin: 0; padding: .9rem 1rem; border: 1px solid #e6e6e2; border-radius: 12px; background: #fff; cursor: pointer; }
        .wl-toggle input[type=checkbox] { position: static !important; opacity: 1 !important; left: auto !important; display: inline-block !important; margin-top: .25rem; flex: none; width: 18px; height: 18px; accent-color: #0f9d74; }   /* the theme hides plain checkboxes */
        .wl-toggle b { display: block; font-size: 14px; font-weight: 600; color: #1d1d1b; }
        .wl-toggle span { display: block; margin-top: .15rem; font-size: 12.5px; color: #8a8a8a; line-height: 1.45; }
        .wl-steps { margin: 0 0 1.25rem; padding-left: 1.1rem; font-size: 13px; color: #555; line-height: 1.65; }
        .wl-actions { display: flex; flex-wrap: wrap; gap: .75rem; align-items: center; margin-top: 1.5rem; }
        .wl-actions .btn { margin: 0; }
        .wl-last { margin: 1rem 0 0; font-size: 12.5px; }
        .wl-codes { width: 100%; max-width: 520px; margin: 0; }
        .wl-codes td { vertical-align: middle; padding: .4rem .75rem .4rem 0; border: 0; }
        .wl-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: .75rem; margin-bottom: 1.25rem; }
        .wl-stat { background: #F3F3F1; border-radius: 12px; padding: .8rem 1rem; }
        .wl-stat b { display: block; font-size: 22px; line-height: 1.2; }
        .wl-stat span { font-size: 12px; color: #6f6f6f; }
        .wl-stat.bad b { color: #d6293e; }
        .wl-pills { display: flex; flex-wrap: wrap; gap: .5rem; margin-bottom: 1.25rem; }
        .wl-pill { display: inline-block; padding: .35rem .9rem; border-radius: 999px; border: 1px solid #dcdcd8; font-size: 13px; color: #444; text-decoration: none !important; background: #fff; }
        .wl-pill.on { background: #0f9d74; border-color: #0f9d74; color: #fff; }
        .wl-table { min-width: 640px; }
        .wl-table td { vertical-align: middle; padding-top: .6rem; padding-bottom: .6rem; }
        .wl-link-form { display: flex; align-items: center; gap: .5rem; margin: 0; }
        .wl-link-form .form-control { min-width: 170px; max-width: 240px; }
        .wl-issue { color: #d6293e; font-size: 12px; margin-top: .2rem; }
        /* The shared pagination does not wrap: with many pages it ran out of the card. */
        .wl-card .pagination { flex-wrap: wrap; justify-content: center; gap: .35rem; max-width: 100%; margin: 0 auto; padding: 0; }
        .wl-card .pagination .page-item { margin: 0; }
        .wl-card nav[aria-label="Page navigation example"] { max-width: 100%; overflow: hidden; }
        @media (max-width: 767px) {
            .wl-card .wl-inner { padding: 1.25rem 1rem; }
            .wl-grid { grid-template-columns: 1fr; }
            .wl-actions .btn { flex: 1 1 100%; }
        }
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

                @if ($errors->any())
                    <div class="alert alert-danger mt-3 mb-0">{{ $errors->first() }}</div>
                @endif

                @if ($companies->count() > 1)
                    <div class="batching-plantaddbox wl-card">
                        <div class="wl-inner">
                            <form method="GET" class="wl-field mb-0">
                                <label class="plant-label">Company</label>
                                <select name="group_company_id" class="form-control new-select" onchange="this.form.submit()">
                                    @foreach ($companies as $company)
                                        <option value="{{ $company->id }}" @selected($company->id == $companyId)>{{ $company->comp_name }}</option>
                                    @endforeach
                                </select>
                            </form>
                        </div>
                    </div>
                @endif

                <form method="POST" action="{{ route('settings.wialon.update') }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="group_company_id" value="{{ $companyId }}">

                    {{-- Connection --}}
                    <div class="batching-plantaddbox wl-card">
                        <div class="wl-inner">
                            <div class="wl-head">
                                <p class="wl-title">Connection</p>
                                <p class="wl-sub">A read-only link to your Wialon account. The Optimizer reads the vehicle list and the positions; it never changes anything in Wialon.</p>
                            </div>
                            <div class="wl-grid">
                                <div class="wl-field">
                                    <label class="plant-label">Wialon token</label>
                                    <input type="password" name="token" class="form-control" autocomplete="off"
                                        placeholder="{{ filled($settings->token) ? 'Saved. Leave empty to keep it.' : 'Paste the token' }}">
                                    <span class="wl-hint">Stored encrypted, only on the server. It is never shown again.</span>
                                </div>
                                <div class="wl-field">
                                    <label class="plant-label">Wialon server</label>
                                    <input type="text" name="host" class="form-control" value="{{ old('host', $settings->host) }}" placeholder="Leave empty for Wialon Hosting">
                                </div>
                                <div class="wl-field">
                                    <label class="plant-label">GPS silent after (minutes)</label>
                                    <input type="number" name="silent_minutes" min="1" max="120" class="form-control" value="{{ old('silent_minutes', $settings->silent_minutes ?: 5) }}">
                                    <span class="wl-hint">A vehicle with no new position for this long is shown as not live.</span>
                                </div>
                                <div class="wl-field">
                                    <label class="plant-label">Reading</label>
                                    <label class="wl-toggle">
                                        <input type="checkbox" id="wialonEnabled" name="enabled" value="1" @checked(old('enabled', $settings->enabled))>
                                        <div><b>Read from Wialon</b><span>The vehicle list every 15 minutes, and the positions of the vehicles on live trips every 30 seconds.</span></div>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- Stages from GPS --}}
                    <div class="batching-plantaddbox wl-card">
                        <div class="wl-inner">
                            @if (config('wialon.auto_stages_enabled'))
                            <div class="wl-head">
                                <p class="wl-title">Stages from GPS</p>
                                <p class="wl-sub">The stage of a truck trip changes by itself from its position. A stage that is already recorded is never changed by GPS.</p>
                            </div>
                            <ul class="wl-steps">
                                <li>At its plant shortly before its time: Loading starts.</li>
                                <li>Leaves the plant: Plant QC ends, On the way starts.</li>
                                <li>Reaches the site: Site QC starts.</li>
                                <li>Stands within 15 m of its pump for a minute: pouring starts. Leaves the pump: pouring ends (pumps with a GPS unit only).</li>
                                <li>Leaves the site: Return starts. Back at the plant: the trip ends.</li>
                                <li>Cleaning, and pouring without a GPS pump, are entered by the driver or Dispatch.</li>
                            </ul>
                            @else
                            <div class="wl-head">
                                <p class="wl-title">Geofences</p>
                                <p class="wl-sub">Every plant and project site has a circular geofence around its saved location, drawn on the map of a live order with its trucks. These are the default radii; a place with a radius of its own keeps it. Stages change only when the driver or Dispatch records them.</p>
                            </div>
                            @endif
                            <div class="wl-grid">
                                @if (config('wialon.auto_stages_enabled'))
                                <div class="wl-full">
                                    <label class="wl-toggle">
                                        <input type="checkbox" id="autoStages" name="auto_stages" value="1" @checked(old('auto_stages', $settings->auto_stages))>
                                        <div><b>Change stages from the GPS position</b><span>Off: stages change only when Dispatch records them.</span></div>
                                    </label>
                                </div>
                                @endif
                                <div class="wl-field">
                                    <label class="plant-label">Default plant radius (metres)</label>
                                    <input type="number" name="plant_radius_m" min="20" max="5000" class="form-control" value="{{ old('plant_radius_m', $settings->plant_radius_m) }}" placeholder="{{ config('wialon.stages.plant_radius_m') }}">
                                    <span class="wl-hint">For a plant with no radius of its own (Settings &gt; Company locations).</span>
                                </div>
                                <div class="wl-field">
                                    <label class="plant-label">Default site radius (metres)</label>
                                    <input type="number" name="site_radius_m" min="20" max="5000" class="form-control" value="{{ old('site_radius_m', $settings->site_radius_m) }}" placeholder="{{ config('wialon.stages.site_radius_m') }}">
                                    <span class="wl-hint">For a project site with no radius of its own (on its project page).</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    @if (config('wialon.auto_stages_enabled'))
                    {{-- Stages nobody updates --}}
                    <div class="batching-plantaddbox wl-card">
                        <div class="wl-inner">
                            <div class="wl-head">
                                <p class="wl-title">Stages that are not updated</p>
                                <p class="wl-sub">What happens when neither GPS nor Dispatch updates a stage. The stage that moved on by itself shows "Auto" as its source, and a stage already recorded is never changed.</p>
                            </div>
                            <div class="wl-grid">
                                <div class="wl-full">
                                    <label class="wl-toggle">
                                        <input type="checkbox" id="stageForward" name="stage_forward" value="1" @checked(old('stage_forward', $settings->stage_forward))>
                                        <div><b>Move a stage on by itself</b><span>Off: a stage waits until GPS or Dispatch updates it. On: it ends after its planned time plus the tolerance below.</span></div>
                                    </label>
                                </div>
                                @php($tol = (array) $settings->stage_tolerance)
                                @foreach (['loading' => 'Loading', 'qc' => 'Plant QC', 'travel' => 'Outbound travel', 'insp' => 'Site QC (inspection)', 'pouring' => 'Pouring', 'cleaning' => 'Cleaning', 'return' => 'Return'] as $key => $label)
                                    <div class="wl-field">
                                        <label class="plant-label">{{ $label }}: tolerance (minutes)</label>
                                        <input type="number" name="tolerance[{{ $key }}]" min="0" max="600" class="form-control" value="{{ old('tolerance.' . $key, $tol[$key] ?? '') }}" placeholder="Never">
                                    </div>
                                @endforeach
                                <div class="wl-full">
                                    <span class="wl-hint" style="margin: -.5rem 0 .25rem;">Leave a stage empty and it never moves on by itself.</span>
                                    <label class="plant-label">In the forecast, a stage that moved on by itself counts</label>
                                    <select name="forecast_auto" class="form-control new-select">
                                        <option value="plan" @selected(old('forecast_auto', $settings->forecast_auto ?: 'plan') === 'plan')>With its planned time, until the real update arrives</option>
                                        <option value="count" @selected(old('forecast_auto', $settings->forecast_auto) === 'count')>As the real time</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>

                    @endif

                    {{-- Unit name codes --}}
                    <div class="batching-plantaddbox wl-card">
                        <div class="wl-inner">
                            <div class="wl-head">
                                <p class="wl-title">Unit name codes</p>
                                <p class="wl-sub">What each code at the start of a Wialon unit name is. Units with an ignored code are not linked.</p>
                            </div>
                            <table class="table wl-codes">
                                <tbody>
                                    @foreach ($codeCounts as $code => $n)
                                        @php($now = $codes[$code] ?? 'ignore')
                                        <tr>
                                            <td style="width: 50%;"><strong>{{ $code }}</strong> <span class="text-muted">· {{ $n }} {{ $n == 1 ? 'unit' : 'units' }}</span></td>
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

                {{-- Vehicles --}}
                <div class="batching-plantaddbox wl-card mb-5">
                    <div class="wl-inner">
                        <div class="wl-head">
                            <p class="wl-title">Vehicles</p>
                            <p class="wl-sub">A unit is linked to the mixer or pump with the same name ("TM 188" = "TM-188"). A name that is missing, used twice or changed in Wialon is flagged here and is never guessed.</p>
                        </div>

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
                                            <td>
                                                @if ($unit->vehicle_id)
                                                    <form method="POST" action="{{ route('settings.wialon.unlink', $unit->id) }}" class="mb-0">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button class="btn btn-sm export-btn">Unlink</button>
                                                    </form>
                                                @else
                                                    <form method="POST" action="{{ route('settings.wialon.link', $unit->id) }}" class="wl-link-form">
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
                        {{-- The app's own pagination: the default view draws huge arrows without Tailwind. --}}
                        {!! $units->links('partials.pagination') !!}
                    </div>
                </div>
            </div>
        </div>
    </section>
@endsection

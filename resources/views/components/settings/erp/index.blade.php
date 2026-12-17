@extends('layouts.auth.app')
@section('content')
    <style>
        .wl-card { margin-top: 1.5rem; }
        .wl-card .wl-inner { padding: 1.75rem 2rem; }
        .wl-head { margin-bottom: 1.25rem; padding-bottom: 1rem; border-bottom: 1px solid #e6e6e2; }
        .wl-title { font-size: 17px; font-weight: 600; margin: 0 0 .25rem; color: #1d1d1b; }
        .wl-sub { font-size: 13px; color: #8a8a8a; margin: 0; line-height: 1.5; }
        .wl-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 1.25rem 1.5rem; }
        .wl-field .form-control { width: 100%; }
        .wl-hint { display: block; margin-top: .4rem; font-size: 12px; color: #8a8a8a; line-height: 1.4; }
        .wl-toggle { display: flex; align-items: flex-start; gap: .85rem; margin: 0; padding: .9rem 1rem; border: 1px solid #e6e6e2; border-radius: 12px; background: #fff; cursor: pointer; }
        .wl-toggle input[type=checkbox] { position: static !important; opacity: 1 !important; left: auto !important; display: inline-block !important; margin-top: .25rem; flex: none; width: 18px; height: 18px; accent-color: #0f9d74; }   /* the theme hides plain checkboxes */
        .wl-toggle b { display: block; font-size: 14px; font-weight: 600; color: #1d1d1b; }
        .wl-toggle span { display: block; margin-top: .15rem; font-size: 12.5px; color: #8a8a8a; line-height: 1.45; }
        .wl-actions { display: flex; flex-wrap: wrap; gap: .75rem; align-items: center; margin-top: 1.5rem; }
        .wl-actions .btn { margin: 0; }
        .wl-last { margin: 1rem 0 0; font-size: 12.5px; }
        .wl-codes { width: 100%; max-width: 560px; margin: 0; }
        .wl-codes td { vertical-align: middle; padding: .4rem .75rem .4rem 0; border: 0; }
        .wl-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: .75rem; margin-top: 1rem; }
        .wl-stat { background: #F3F3F1; border-radius: 12px; padding: .8rem 1rem; }
        .wl-stat b { display: block; font-size: 22px; line-height: 1.2; }
        .wl-stat span { font-size: 12px; color: #6f6f6f; }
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
                            <h1>ERP</h1>
                            <h6><span class="active">Settings</span> <i class="fa fa-angle-right" aria-hidden="true"></i> ERP</h6>
                        </div>
                    </div>
                    <div class="col-md-3 col-4 text-right">
                        <a href="{{ route('settings.home') }}" class="btn back-btn">Back</a>
                    </div>
                </div>

                @if ($errors->any())
                    <div class="alert alert-danger mt-3 mb-0">{{ $errors->first() }}</div>
                @endif

                <form method="POST" action="{{ route('settings.erp.update') }}">
                    @csrf
                    @method('PUT')

                    {{-- Connection --}}
                    <div class="batching-plantaddbox wl-card">
                        <div class="wl-inner">
                            <div class="wl-head">
                                <p class="wl-title">Connection</p>
                                <p class="wl-sub">A read-only link to RMB's ERP. The Optimizer reads customers, projects, mixes, trucks and pumps; it never sends anything to the ERP.</p>
                            </div>
                            <div class="wl-grid">
                                <div class="wl-field">
                                    <label class="plant-label">ERP key</label>
                                    <input type="password" name="api_key" class="form-control" autocomplete="off"
                                        placeholder="{{ $keySource === 'saved' ? 'Saved. Leave empty to keep it.' : ($keySource === 'env' ? 'Set on the server. Paste a key here to replace it.' : 'Paste the key RMB IT sent') }}">
                                    <span class="wl-hint">Stored encrypted, only on the server. It is never shown again.</span>
                                </div>
                                <div class="wl-field">
                                    <label class="plant-label">ERP address</label>
                                    <input type="text" name="base_url" class="form-control" value="{{ old('base_url', $settings->base_url) }}" placeholder="{{ config('erp.base_url') }}">
                                    <span class="wl-hint">Leave empty for {{ config('erp.base_url') }}.</span>
                                </div>
                                <div class="wl-field">
                                    <label class="plant-label">Reading</label>
                                    <label class="wl-toggle">
                                        <input type="checkbox" name="enabled" value="1" @checked(old('enabled', $settings->enabled))>
                                        <div><b>Read from the ERP</b><span>Switch on when the key is saved and the test below succeeds. Until then nothing is read.</span></div>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- Companies --}}
                    <div class="batching-plantaddbox wl-card">
                        <div class="wl-inner">
                            <div class="wl-head">
                                <p class="wl-title">Companies</p>
                                <p class="wl-sub">Every record in the ERP belongs to a company code. Choose the company here each code belongs to. A record of a code that is not chosen is left out and shown as not matched.</p>
                            </div>
                            <table class="wl-codes">
                                @foreach ($erpCompanies as $code)
                                    <tr>
                                        <td><b>{{ $code }}</b></td>
                                        <td>
                                            <select name="companies[{{ $code }}]" class="form-control new-select">
                                                <option value="">Not chosen</option>
                                                @foreach ($companies as $company)
                                                    <option value="{{ $company->id }}" @selected((string) old('companies.' . $code, $maps[$code] ?? '') === (string) $company->id)>{{ $company->comp_name }}</option>
                                                @endforeach
                                            </select>
                                        </td>
                                    </tr>
                                @endforeach
                            </table>
                        </div>
                    </div>

                    <div class="wl-actions">
                        <button type="submit" class="btn btn-success">Save</button>
                        <button type="submit" form="erpTestForm" class="btn export-btn">Test connection</button>
                        <button type="submit" form="erpSyncForm" class="btn export-btn">Read customers, projects and mixes now</button>
                    </div>
                </form>
                <form id="erpTestForm" method="POST" action="{{ route('settings.erp.test') }}">@csrf</form>
                <form id="erpSyncForm" method="POST" action="{{ route('settings.erp.sync') }}">@csrf</form>

                @if ($settings->last_test_at)
                    <p class="wl-last {{ $settings->last_test_ok ? 'text-muted' : 'text-danger' }}">
                        Last test {{ $settings->last_test_at->diffForHumans() }}: {{ $settings->last_test_message }}
                    </p>
                    @if ($settings->last_test_ok && $settings->last_test_counts)
                        <div class="wl-stats">
                            @foreach ($settings->last_test_counts as $resource => $count)
                                <div class="wl-stat"><b>{{ number_format($count) }}</b><span>{{ str_replace('-', ' ', ucfirst($resource)) }} in the ERP</span></div>
                            @endforeach
                        </div>
                    @endif
                @endif

                @if ($records->isNotEmpty())
                    <div class="wl-stats">
                        @foreach (['customers' => 'Customers', 'projects' => 'Projects', 'mixes' => 'Mixes'] as $key => $title)
                            @if ($records->has($key))
                                <div class="wl-stat"><b>{{ number_format((int) $records[$key]->linked) }} / {{ number_format((int) $records[$key]->total) }}</b><span>{{ $title }} linked to ours</span></div>
                            @endif
                        @endforeach
                    </div>
                    <p class="wl-last"><a href="{{ route('settings.erp.records') }}">See the records and link the ones that are not linked</a></p>
                @endif

                @if ($settings->last_sync_at)
                    <p class="wl-last {{ $settings->last_sync_ok ? 'text-muted' : 'text-danger' }}">
                        Last sync {{ $settings->last_sync_at->diffForHumans() }}: {{ $settings->last_sync_message }}
                    </p>
                @endif
            </div>
        </div>
    </section>
@endsection

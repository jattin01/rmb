@extends('layouts.auth.app')
@section('content')
    <style>
        .wl-card { margin-top: 1.5rem; }
        .wl-card .wl-inner { padding: 1.75rem 2rem; }
        .wl-head { margin-bottom: 1.25rem; padding-bottom: 1rem; border-bottom: 1px solid #e6e6e2; }
        .wl-title { font-size: 17px; font-weight: 600; margin: 0 0 .25rem; color: #1d1d1b; }
        .wl-sub { font-size: 13px; color: #8a8a8a; margin: 0; line-height: 1.5; }
        .wl-pills { display: flex; flex-wrap: wrap; gap: .5rem; margin-bottom: 1rem; }
        .wl-pill { display: inline-block; padding: .35rem .9rem; border-radius: 999px; border: 1px solid #dcdcd8; font-size: 13px; color: #444; text-decoration: none !important; background: #fff; }
        .wl-pill.on { background: #0f9d74; border-color: #0f9d74; color: #fff; }
        .wl-table { min-width: 720px; }
        .wl-table td { vertical-align: middle; padding-top: .6rem; padding-bottom: .6rem; }
        .wl-link-form { display: flex; align-items: center; gap: .5rem; margin: 0; }
        .wl-link-form .form-control { min-width: 220px; max-width: 320px; }
        .wl-issue { color: #d6293e; font-size: 12px; margin-top: .2rem; }
        .wl-card .pagination { flex-wrap: wrap; justify-content: center; gap: .35rem; max-width: 100%; margin: 0 auto; padding: 0; }
        .wl-card .pagination .page-item { margin: 0; }
        .wl-card nav[aria-label="Page navigation example"] { max-width: 100%; overflow: hidden; }
        @media (max-width: 767px) { .wl-card .wl-inner { padding: 1.25rem 1rem; } }
    </style>

    <section class="content">
        <div class="container-fluid">
            <div class="px-sm-4">
                <div class="row mt-0 mt-sm-3 align-items-center justify-content-between">
                    <div class="col-md-8 col-8 mb-sm-0 mb-2">
                        <div class="top-head">
                            <h1>ERP records</h1>
                            <h6><span class="active">Settings</span> <i class="fa fa-angle-right" aria-hidden="true"></i> ERP <i class="fa fa-angle-right" aria-hidden="true"></i> Records</h6>
                        </div>
                    </div>
                    <div class="col-md-3 col-4 text-right">
                        <a href="{{ route('settings.erp') }}" class="btn back-btn">Back</a>
                    </div>
                </div>

                @if ($errors->any())
                    <div class="alert alert-danger mt-3 mb-0">{{ $errors->first() }}</div>
                @endif

                <div class="batching-plantaddbox wl-card">
                    <div class="wl-inner">
                        <div class="wl-head">
                            <p class="wl-title">{{ $titles[$resource] }} from the ERP</p>
                            <p class="wl-sub">{{ number_format((int) $counts->linked) }} of {{ number_format((int) $counts->total) }} are linked to ours. A record that is not linked has no match here yet, or the match is not clear: link it by hand. Linking changes nothing in the {{ strtolower($titles[$resource]) }} here.</p>
                        </div>

                        <div class="wl-pills">
                            @foreach ($titles as $key => $title)
                                <a class="wl-pill {{ $key === $resource ? 'on' : '' }}" href="{{ route('settings.erp.records', ['resource' => $key]) }}">{{ $title }}</a>
                            @endforeach
                        </div>
                        <div class="wl-pills">
                            @foreach (['unlinked' => 'Not linked', 'linked' => 'Linked', 'all' => 'All', 'gone' => 'Gone from the ERP (' . $gone . ')'] as $key => $label)
                                <a class="wl-pill {{ $key === $show ? 'on' : '' }}" href="{{ route('settings.erp.records', ['resource' => $resource, 'show' => $key, 'q' => request('q')]) }}">{{ $label }}</a>
                            @endforeach
                        </div>
                        <form method="GET" class="mb-3">
                            <input type="hidden" name="resource" value="{{ $resource }}">
                            <input type="hidden" name="show" value="{{ $show }}">
                            <input type="text" name="q" value="{{ request('q') }}" class="form-control" style="max-width: 320px;" placeholder="Search by name or code">
                        </form>

                        <datalist id="erpLocal">
                            @foreach ($choices as $id => $label)
                                <option value="{{ $label }} #{{ $id }}"></option>
                            @endforeach
                        </datalist>

                        <div class="table-responsive">
                            <table class="table wl-table">
                                <thead>
                                    <tr><th>Company</th><th>ERP code</th><th>Name in the ERP</th><th>ERP status</th><th>Linked to</th></tr>
                                </thead>
                                <tbody>
                                    @forelse ($rows as $row)
                                        <tr>
                                            <td>{{ $row->erp_company_code }}</td>
                                            <td>{{ $row->erp_code }}</td>
                                            <td>
                                                {{ $row->name }}
                                                @if ($row->removed_at)<span class="text-muted"> (gone from the ERP)</span>@endif
                                                @if ($row->issue)<div class="wl-issue">{{ $issues[$row->issue] ?? $row->issue }}</div>@endif
                                            </td>
                                            <td>
                                                {{ $row->erp_status ?: '-' }}
                                                @if ($deleteField && (string) ($row->data[$deleteField] ?? '0') === '1')<div class="wl-issue">Deleted in the ERP</div>@endif
                                            </td>
                                            <td>
                                                @if ($row->local_id)
                                                    <form method="POST" action="{{ route('settings.erp.unlink', $row->id) }}" class="wl-link-form">
                                                        @csrf @method('DELETE')
                                                        <span>{{ $linkedNames[$row->local_id] ?? ('#' . $row->local_id) }} <span class="text-muted">({{ $row->link_source }})</span></span>
                                                        <button class="btn export-btn" type="submit">Unlink</button>
                                                    </form>
                                                @else
                                                    <form method="POST" action="{{ route('settings.erp.link', $row->id) }}" class="wl-link-form">
                                                        @csrf
                                                        <input type="text" name="local" list="erpLocal" class="form-control" placeholder="Search ours" autocomplete="off">
                                                        <button class="btn btn-success" type="submit">Link</button>
                                                    </form>
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="5" class="text-muted">Nothing here.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        {{ $rows->links() }}
                    </div>
                </div>
            </div>
        </div>
    </section>
@endsection

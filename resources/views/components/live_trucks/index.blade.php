@extends('layouts.auth.app')
@section('content')
    <style>
        .lt-card { margin-top: 1.5rem; }
        .lt-card .lt-inner { padding: 1.5rem 1.75rem; }
        .lt-title { font-size: 17px; font-weight: 600; margin: 0 0 .25rem; color: #1d1d1b; }
        .lt-sub { font-size: 13px; color: #8a8a8a; margin: 0 0 1rem; line-height: 1.5; }
        .lt-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: .75rem; }
        .lt-stat { background: #F3F3F1; border-radius: 12px; padding: .8rem 1rem; }
        .lt-stat b { display: block; font-size: 22px; line-height: 1.2; }
        .lt-stat span { font-size: 12px; color: #6f6f6f; }
        #liveTrucksMap { width: 100%; height: 480px; border-radius: 14px; overflow: hidden; background: #eceae5; }
        .lt-legend { display: flex; flex-wrap: wrap; gap: .4rem 1.1rem; margin: .85rem 0 0; font-size: 12.5px; color: #555; }
        .lt-dot { display: inline-block; width: 11px; height: 11px; border-radius: 50%; margin-right: .35rem; vertical-align: -1px; }
        .lt-sq { border-radius: 2px; }
        .lt-pills { display: flex; flex-wrap: wrap; gap: .5rem; margin-bottom: 1rem; }
        .lt-pill { display: inline-block; padding: .35rem .9rem; border-radius: 999px; border: 1px solid #dcdcd8; font-size: 13px; color: #444; background: #fff; cursor: pointer; }
        .lt-pill.on { background: #0f9d74; border-color: #0f9d74; color: #fff; }
        .lt-table { min-width: 720px; }
        .lt-table td { vertical-align: middle; padding-top: .55rem; padding-bottom: .55rem; }
        .lt-table tbody tr { cursor: pointer; }
        .lt-table tbody tr:hover { background: #f7f7f5; }
        .lt-status { font-weight: 600; }
        .lt-gps { display: inline-block; padding: .15rem .6rem; border-radius: 999px; font-size: 12px; font-weight: 600; }
        .lt-gps.ok { background: #d9f2e8; color: #0b7a58; }
        .lt-gps.wait { background: #fff3cd; color: #8a6100; }
        .lt-gps.no { background: #f8d7da; color: #a12a35; }
        .lt-search { max-width: 260px; margin-bottom: 1rem; }
        .lt-pager { display: flex; justify-content: center; align-items: center; gap: .35rem; margin-top: 1.2rem; flex-wrap: wrap; }
        .lt-pager .lt-pg { min-width: 36px; height: 36px; padding: 0 .6rem; border-radius: 10px; border: 1px solid #dcdcd8; background: #fff; color: #444; font-size: 13px; cursor: pointer; }
        .lt-pager .lt-pg.on { background: #0f9d74; border-color: #0f9d74; color: #fff; }
        .lt-pager .lt-pg:disabled { opacity: .4; cursor: default; }
        .lt-pager .lt-info { font-size: 12.5px; color: #777; margin: 0 .6rem; }
        @media (max-width: 767px) {
            .lt-card .lt-inner { padding: 1.1rem 1rem; }
            #liveTrucksMap { height: 360px; }
        }
    </style>

    <section class="content">
        <div class="container-fluid">
            <div class="px-sm-4">
                <div class="row mt-0 mt-sm-3 align-items-center justify-content-between">
                    <div class="col-md-8 col-8 mb-sm-0 mb-2">
                        <div class="top-head">
                            <h1>Live Trucks</h1>
                            <h6><span class="active">Schedule</span> <i class="fa fa-angle-right" aria-hidden="true"></i> Live Trucks</h6>
                        </div>
                    </div>
                    @if ($companies->count() > 1)
                        <div class="col-md-3 col-4">
                            <form method="GET">
                                <select name="group_company_id" class="form-control new-select" onchange="this.form.submit()">
                                    @foreach ($companies as $company)
                                        <option value="{{ $company->id }}" @selected($company->id == $companyId)>{{ $company->comp_name }}</option>
                                    @endforeach
                                </select>
                            </form>
                        </div>
                    @endif
                </div>

                <div class="batching-plantaddbox lt-card">
                    <div class="lt-inner">
                        <div class="lt-stats">
                            <div class="lt-stat"><b id="ltCountAll">0</b><span>Vehicles on the map</span></div>
                            <div class="lt-stat"><b id="ltCountLive">0</b><span>Live (GPS reporting)</span></div>
                            <div class="lt-stat"><b id="ltCountTrip" style="color:#7c3aed;">0</b><span>On a trip</span></div>
                            <div class="lt-stat"><b id="ltCountLater" style="color:#d97706;">0</b><span>Later today</span></div>
                            <div class="lt-stat"><b id="ltCountFree" style="color:#0284c7;">0</b><span>Free</span></div>
                            <div class="lt-stat"><b id="ltCountNoGps" style="color:#a12a35;">0</b><span>Not linked to a GPS unit</span></div>
                        </div>
                    </div>
                </div>

                <div class="batching-plantaddbox lt-card">
                    <div class="lt-inner">
                        <p class="lt-title">Map</p>
                        <p class="lt-sub">Every mixer and pump with a Wialon unit, updated every 15 seconds. The orange circles are the plants, the green circles the sites of the orders on a trip.</p>
                        <div id="liveTrucksMap"></div>
                        <div class="lt-legend">
                            <span><i class="lt-dot" style="background:#7c3aed;"></i>On a trip</span>
                            <span><i class="lt-dot" style="background:#f59e0b;"></i>Assigned later today</span>
                            <span><i class="lt-dot" style="background:#0ea5e9;"></i>Free</span>
                            <span><i class="lt-dot" style="background:#9aa0a6;"></i>Not live (no recent position)</span>
                            <span><i class="lt-dot lt-sq" style="background:#555;"></i>Square = pump, circle = mixer</span>
                            <span><i class="lt-dot" style="background:#d97706;opacity:.4;"></i>Plant geofence</span>
                            <span><i class="lt-dot" style="background:#0f766e;opacity:.4;"></i>Site geofence</span>
                        </div>
                    </div>
                </div>

                <div class="batching-plantaddbox lt-card mb-5">
                    <div class="lt-inner">
                        <p class="lt-title">All mixers and pumps <span id="ltUpdated" class="text-muted" style="font-size: 12px; font-weight: 400;"></span></p>
                        <div class="lt-pills" id="ltPills">
                            <span class="lt-pill on" data-filter="all">All</span>
                            <span class="lt-pill" data-filter="on_trip">On a trip</span>
                            <span class="lt-pill" data-filter="later">Later today</span>
                            <span class="lt-pill" data-filter="free">Free</span>
                            <span class="lt-pill" data-filter="not_live">Not live</span>
                            <span class="lt-pill" data-filter="linked">Linked to a GPS unit</span>
                            <span class="lt-pill" data-filter="not_linked">Not linked to a GPS unit</span>
                        </div>
                        <input type="text" id="ltSearch" class="form-control lt-search" placeholder="Search a vehicle">
                        <div class="table-responsive">
                            <table class="table general-table lt-table">
                                <thead>
                                    <tr><th>Vehicle</th><th>GPS</th><th>Status</th><th>Order</th><th>Stage</th><th>Speed</th><th>Last seen</th></tr>
                                </thead>
                                <tbody id="ltRows">
                                    <tr><td colspan="7" class="text-muted">Loading...</td></tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="lt-pager" id="ltPager"></div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <script>
        (function () {
            var feedUrl = "{{ route('web.liveTrucks.feed', ['group_company_id' => $companyId]) }}";
            var data = @json($data);
            var map = null, markers = {}, shapes = [], fitted = false, filter = 'all', info = null;
            var COLORS = {on_trip: '#7c3aed', later: '#f59e0b', free: '#0ea5e9', not_live: '#9aa0a6'};
            var LABELS = {on_trip: 'On a trip', later: 'Later today', free: 'Free'};

            function esc(v) {
                return String(v === null || v === undefined ? '' : v).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; });
            }
            function ago(seconds) {
                if (seconds === null || seconds === undefined) { return '-'; }
                if (seconds < 60) { return seconds + ' sec ago'; }
                var m = Math.round(seconds / 60);
                if (m < 60) { return m + ' min ago'; }
                var h = Math.floor(m / 60);
                if (h < 48) { return h + ' h ' + (m % 60) + ' min ago'; }
                return Math.floor(h / 24) + ' days ago';
            }
            function key(v) { return v.type + ':' + v.name; }
            function colorOf(v) { return v.live ? COLORS[v.status] : COLORS.not_live; }
            function icon(v) {
                var c = colorOf(v);
                var path = v.type === 'pump' ? 'M -7,-7 7,-7 7,7 -7,7 z' : google.maps.SymbolPath.CIRCLE;
                return {path: path, scale: v.type === 'pump' ? 1 : 8, fillColor: c, fillOpacity: v.live ? 1 : 0.6, strokeColor: '#fff', strokeWeight: 2};
            }
            function statusText(v) { return v.live ? (LABELS[v.status] || '') : 'Not live'; }
            function popup(v) {
                return '<strong>' + esc(v.name) + '</strong> <span style="color:#777;">(' + (v.type === 'pump' ? 'pump' : 'mixer') + ')</span><br>' + esc(statusText(v))
                    + (v.orderNo ? '<br>Order ' + esc(v.orderNo) + ' · trip ' + esc(v.trip) + (v.stage ? ' · ' + esc(v.stage) : '') : '')
                    + '<br>' + (v.speedKmh !== null ? v.speedKmh + ' km/h · ' : '') + esc(ago(v.ageSeconds)) + (v.source === 'phone' ? ' · <em>driver phone</em>' : '');
            }

            function counts() {
                var c = data.counts;
                document.getElementById('ltCountAll').textContent = c.all;
                document.getElementById('ltCountLive').textContent = c.live;
                document.getElementById('ltCountTrip').textContent = c.on_trip;
                document.getElementById('ltCountLater').textContent = c.later;
                document.getElementById('ltCountFree').textContent = c.free;
                document.getElementById('ltCountNoGps').textContent = c.not_linked || 0;
                document.getElementById('ltUpdated').textContent = '· updated ' + data.serverTime.slice(11, 19);
            }

            var PAGE = 25, page = 1, query = '';
            function visible(v) {
                if (filter === 'all' || filter === 'linked') { return true; }
                if (filter === 'not_live') { return !v.live; }
                return v.status === filter;
            }
            function gpsBadge(v) {
                if (v.onMap) { return '<span class="lt-gps ok">Linked</span>'; }
                if (v.linked) { return '<span class="lt-gps wait">Linked, no position yet</span>'; }
                return '<span class="lt-gps no">Not linked</span>';
            }
            function listRows() {
                var rows = data.vehicles.map(function (v) { v.onMap = true; v.linked = true; return v; })
                    .concat((data.others || []).map(function (o) { o.onMap = false; return o; }));
                var q = query.trim().toLowerCase();
                return rows.filter(function (v) {
                    if (q && v.name.toLowerCase().indexOf(q) === -1) { return false; }
                    if (filter === 'not_linked') { return !v.linked; }
                    if (filter === 'linked') { return v.linked; }
                    if (!v.onMap) { return filter === 'all'; }
                    return visible(v);
                });
            }
            function drawPager(total, pages) {
                var el = document.getElementById('ltPager');
                if (pages <= 1) { el.innerHTML = total ? '<span class="lt-info">' + total + ' vehicles</span>' : ''; return; }
                var html = '<button class="lt-pg" data-p="' + (page - 1) + '"' + (page === 1 ? ' disabled' : '') + '><i class="fa fa-angle-left"></i></button>';
                var from = Math.max(1, page - 2), to = Math.min(pages, page + 2);
                if (from > 1) { html += '<button class="lt-pg" data-p="1">1</button>' + (from > 2 ? '<span class="lt-info">...</span>' : ''); }
                for (var i = from; i <= to; i++) { html += '<button class="lt-pg' + (i === page ? ' on' : '') + '" data-p="' + i + '">' + i + '</button>'; }
                if (to < pages) { html += (to < pages - 1 ? '<span class="lt-info">...</span>' : '') + '<button class="lt-pg" data-p="' + pages + '">' + pages + '</button>'; }
                html += '<button class="lt-pg" data-p="' + (page + 1) + '"' + (page === pages ? ' disabled' : '') + '><i class="fa fa-angle-right"></i></button>';
                html += '<span class="lt-info">' + total + ' vehicles</span>';
                el.innerHTML = html;
            }

            function drawTable() {
                var all = listRows(), pages = Math.max(1, Math.ceil(all.length / PAGE));
                if (page > pages) { page = pages; }
                var rows = all.slice((page - 1) * PAGE, page * PAGE);
                document.getElementById('ltRows').innerHTML = rows.length ? rows.map(function (v) {
                    var name = '<td><strong>' + esc(v.name) + '</strong> <span class="text-muted small">· ' + (v.type === 'pump' ? 'pump' : 'mixer') + (v.source === 'phone' ? ' · phone' : '') + '</span></td>';
                    if (!v.onMap) {
                        return '<tr>' + name + '<td>' + gpsBadge(v) + '</td><td>' + (v.status === 'free' ? '<span class="text-muted">-</span>' : '<span class="lt-status" style="color:' + COLORS[v.status] + ';">' + esc(LABELS[v.status] || '') + '</span>') + '</td><td colspan="4" class="text-muted">' + (v.linked ? 'No GPS position yet' : 'No GPS unit linked (Settings > GPS)') + '</td></tr>';
                    }
                    return '<tr data-key="' + esc(key(v)) + '">' + name + '<td>' + gpsBadge(v) + '</td>'
                        + '<td><span class="lt-status" style="color:' + colorOf(v) + ';">' + esc(statusText(v)) + '</span></td>'
                        + '<td>' + (v.orderNo ? esc(v.orderNo) + ' <span class="text-muted small">trip ' + esc(v.trip) + '</span>' : '<span class="text-muted">-</span>') + '</td>'
                        + '<td>' + (v.stage ? esc(v.stage) : '<span class="text-muted">-</span>') + '</td>'
                        + '<td>' + (v.speedKmh !== null ? v.speedKmh + ' km/h' : '-') + '</td>'
                        + '<td>' + (v.recordedAt ? esc(v.recordedAt.slice(11, 16)) + ' <span class="text-muted small">' + esc(ago(v.ageSeconds)) + '</span>' : '-') + '</td></tr>';
                }).join('') : '<tr><td colspan="7" class="text-muted">No vehicles in this list.</td></tr>';
                drawPager(all.length, pages);
            }

            function drawMap() {
                if (!map) { return; }
                var seen = {}, bounds = new google.maps.LatLngBounds(), focusPoints = [];
                data.vehicles.forEach(function (v) {
                    var k = key(v), pos = {lat: v.lat, lng: v.lng};
                    seen[k] = true;
                    if (markers[k]) {
                        markers[k].setPosition(pos);
                        markers[k].setIcon(icon(v));
                        markers[k].setTitle(v.name);
                    } else {
                        markers[k] = new google.maps.Marker({position: pos, map: map, title: v.name, icon: icon(v)});
                        markers[k].addListener('click', function () { openInfo(k); });
                    }
                    markers[k].setVisible(filter !== 'not_linked' && visible(v));
                    markers[k]._v = v;
                    bounds.extend(pos);
                    // The first view: the vehicles that are reporting now (a unit that stopped reporting long ago can be anywhere).
                    if (v.live) { focusPoints.push(pos); }
                });
                Object.keys(markers).forEach(function (k) { if (!seen[k]) { markers[k].setMap(null); delete markers[k]; } });

                shapes.forEach(function (s) { s.setMap(null); });
                shapes = [];
                (data.places || []).forEach(function (p) {
                    var color = p.kind === 'plant' ? '#d97706' : '#0f766e';
                    var c = new google.maps.Circle({map: map, center: {lat: p.lat, lng: p.lng}, radius: p.radius, strokeColor: color, strokeOpacity: 0.9, strokeWeight: 2, fillColor: color, fillOpacity: 0.15});
                    var i = new google.maps.InfoWindow({content: '<strong>' + esc((p.kind === 'plant' ? 'Plant: ' : 'Site: ') + p.name) + '</strong><br>Geofence radius ' + p.radius + ' m'});
                    c.addListener('click', function (e) { i.setPosition(e.latLng); i.open(map); });
                    shapes.push(c);
                    bounds.extend({lat: p.lat, lng: p.lng});
                    focusPoints.push({lat: p.lat, lng: p.lng});
                });

                if (!fitted && data.vehicles.length) {
                    if (focusPoints.length) {
                        // The first view is where most vehicles are: points farther than 150 km from the middle one (a stray unit, a wrong location) are left out.
                        var lats = focusPoints.map(function (p) { return p.lat; }).sort(function (a, b) { return a - b; });
                        var lngs = focusPoints.map(function (p) { return p.lng; }).sort(function (a, b) { return a - b; });
                        var mid = {lat: lats[Math.floor(lats.length / 2)], lng: lngs[Math.floor(lngs.length / 2)]};
                        var near = new google.maps.LatLngBounds(), n = 0;
                        focusPoints.forEach(function (p) {
                            var km = google.maps.geometry ? google.maps.geometry.spherical.computeDistanceBetween(mid, p) / 1000 : Math.hypot((p.lat - mid.lat) * 111, (p.lng - mid.lng) * 100);
                            if (km <= 150) { near.extend(p); n++; }
                        });
                        map.fitBounds(n ? near : bounds, 50);
                    } else {
                        map.fitBounds(bounds, 50);
                    }
                    fitted = true;
                }
            }

            function openInfo(k) {
                var m = markers[k];
                if (!m || !m._v) { return; }
                if (!info) { info = new google.maps.InfoWindow(); }
                info.setContent(popup(m._v));
                info.open(map, m);
            }

            function render() {
                counts();
                drawTable();
                drawMap();
            }

            document.getElementById('ltPills').addEventListener('click', function (e) {
                var pill = e.target.closest('.lt-pill');
                if (!pill) { return; }
                filter = pill.getAttribute('data-filter');
                page = 1;
                [].forEach.call(document.querySelectorAll('#ltPills .lt-pill'), function (p) { p.classList.toggle('on', p === pill); });
                render();
            });
            document.getElementById('ltSearch').addEventListener('input', function () { query = this.value; page = 1; drawTable(); });
            document.getElementById('ltPager').addEventListener('click', function (e) {
                var b = e.target.closest('button[data-p]');
                if (!b || b.disabled) { return; }
                page = parseInt(b.getAttribute('data-p'), 10);
                drawTable();
            });
            document.getElementById('ltRows').addEventListener('click', function (e) {
                var tr = e.target.closest('tr[data-key]');
                if (!tr || !map) { return; }
                var m = markers[tr.getAttribute('data-key')];
                if (m) { map.panTo(m.getPosition()); map.setZoom(Math.max(map.getZoom(), 14)); openInfo(tr.getAttribute('data-key')); window.scrollTo({top: document.getElementById('liveTrucksMap').offsetTop - 80, behavior: 'smooth'}); }
            });

            function poll() {
                fetch(feedUrl, {headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}})
                    .then(function (r) { return r.json(); })
                    .then(function (d) { data = d; render(); })
                    .catch(function (e) { console.log('Live trucks: ', e); });
            }

            // The map script of the layout loads asynchronously.
            var tries = 0;
            (function start() {
                if (window.google && google.maps && google.maps.Map) {
                    map = new google.maps.Map(document.getElementById('liveTrucksMap'), {center: {lat: 25.1, lng: 55.2}, zoom: 10, mapTypeControl: true, streetViewControl: false});
                    render();
                    setInterval(poll, 15000);
                } else if (tries++ < 60) {
                    setTimeout(start, 250);
                } else {
                    counts();
                    drawTable();
                    document.getElementById('liveTrucksMap').innerHTML = '<p class="text-muted p-4">The map could not load. The list below still updates.</p>';
                    setInterval(poll, 15000);
                }
            })();
        })();
    </script>
@endsection

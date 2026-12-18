<div class="modal fade filter-modal order-model" id="liveOrderTrackDetails" tabindex="-1" role="dialog"
    aria-labelledby="exampleModalLabel" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header border-0">
                <h5 class="modal-title" id="exampleModalLabel"></h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <img src="{{asset('assets/img/filter-close.svg')}}" alt=""> close
                </button>
            </div>
            <div class="modal-body" style="min-height:100vh">
                @if ($orderDetail)
                <div class="filter-contentbox">
                    <h6>Order {{$orderDetail -> order_no}}</h6>
                </div>

                <div class="order-map mt-3" id="map">

                </div>

                <div id="orderTracking" style="margin-top: 1.75rem;">
                    <p style="font-size: 16px; font-weight: 600; margin: 0 0 .25rem;">Trucks on this order</p>
                    <p id="orderTrackingNote" style="font-size: 12.5px; color: #8a8a8a; margin: 0 0 1rem;">GPS position from Wialon, refreshed every 15 seconds. On the map: the plant geofence (orange circle), the site geofence (green circle) and the trucks of this order.</p>
                    <div id="orderGeofenceButtons" style="display: flex; flex-wrap: wrap; gap: .5rem; margin: 0 0 1rem;"></div>
                    <div class="table-responsive">
                        <table class="table general-table">
                            <thead>
                                <tr><th>Truck</th><th>Trip</th><th>Stage</th><th>GPS</th><th>Speed</th><th>Last seen</th></tr>
                            </thead>
                            <tbody id="orderTrackingRows">
                                <tr><td colspan="6" class="text-muted">Loading...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div id="orderForecast" style="margin-top: 2rem;">
                    <p style="font-size: 16px; font-weight: 600; margin: 0 0 .25rem;">Forecast against plan</p>
                    <p style="font-size: 12.5px; color: #8a8a8a; margin: 0 0 1rem;">From the actual stage times. A stage that is running counts at least the time it has already taken; the stages to come take their planned time. This only shows the forecast: the schedule is not changed.</p>
                    <div id="orderForecastError" class="alert alert-danger" style="display: none;"></div>
                    <div id="orderForecastBody"><span class="text-muted">Loading...</span></div>
                </div>

                <div id="orderStages" style="margin-top: 2rem;">
                    <p style="font-size: 16px; font-weight: 600; margin: 0 0 .25rem;">Stages (Dispatch)</p>
                    <p style="font-size: 12.5px; color: #8a8a8a; margin: 0 0 1rem;">Start a trip, finish its current stage, or correct the times of a stage. Times are the company clock. GPS changes stages by itself when it is switched on; the first update of a stage stays. Planned times are never changed here.</p>
                    <div id="orderStagesError" class="alert alert-danger" style="display: none;"></div>
                    <div id="orderQcBox" class="d-flex align-items-center" style="gap: .75rem; margin-bottom: 1rem; flex-wrap: wrap; display: none;"></div>
                    <div class="d-flex align-items-center" style="gap: .75rem; margin-bottom: 1rem; flex-wrap: wrap;">
                        <select id="orderStagesJob" class="form-control" style="max-width: 320px;" onchange="renderOrderStages()"></select>
                        <span id="orderStagesStart"></span>
                    </div>
                    <div class="table-responsive">
                        <table class="table general-table">
                            <thead>
                                <tr><th>Stage</th><th>Planned</th><th>Actual</th><th>Source</th><th>Action</th></tr>
                            </thead>
                            <tbody id="orderStagesRows">
                                <tr><td colspan="5" class="text-muted">Loading...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="order-details mt-4">
                    <div class="row">
                        <div class="col-md-6 mb-sm-0 mb-2">
                            <div class="order-detailscontent">
                                <h1>Order Details</h1>
                                <div class="d-flex justify-content-between mt-sm-3 mt-2">
                                    <div>
                                        <p>Delivery Date</p>
                                        <h6>{{Carbon\Carbon::parse($orderDetail -> planned_start_time) -> format('d F,
                                            Y')}}</h6>
                                    </div>

                                </div>
                                <div class="d-flex justify-content-between mt-sm-3 mt-2">
                                    <div>
                                        <p>Delivery Time</p>
                                        <h6>{{Carbon\Carbon::parse($orderDetail -> planned_start_time) -> format('h:i
                                            A')}}</h6>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between mt-sm-3 mt-2">
                                    <div>
                                        <p>Interval</p>
                                        <h6>{{$orderDetail -> interval}} Mins</h6>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">

                            <div class="customer-infotext">
                                <div class="customer-infotextinner">
                                    <h6>Customer Info</h6>

                                    <div class="customer-timeline">
                                        <div class="customer-timelineinner">
                                            <p>Company</p>
                                            <h4>{{$orderDetail -> customer_company_name()}}</h4>
                                        </div>
                                        <div class="customer-timelineinner">
                                            <p>Project</p>
                                            <h4>{{$orderDetail -> project_detail ?-> name}}</h4>
                                        </div>
                                        <div class="customer-timelineinner">
                                            <p>Site Location</p>
                                            <h4>{{$orderDetail -> customer_site ?-> name}}</h4>
                                        </div>
                                    </div>
                                </div>
                            </div>

                        </div>
                    </div>
                </div>

                <div class="mix-details mt-sm-5 mt-3">
                    <h2>Mix Details</h2>
                    <div class="row mt-sm-3 mt-2">
                        <div class="col-md-8">
                            <div class="row">
                                <div class="col-md-4 col-7">
                                    <p>Mix</p>
                                    <h6>{{$orderDetail -> customer_product ?-> product_name}}</h6>
                                </div>
                                <div class="col-md-3 col-5">
                                    <p>Qty.</p>
                                    <h6>{{$orderDetail -> quantity}}</h6>
                                </div>
                                <div class="col-md-5 col-7 mt-2 mt-sm-0">
                                    <p>Technician Required</p>
                                    <h6>{{$orderDetail -> is_technician_required ? 'Yes' : 'No'}}</h6>
                                </div>

                                <div class="col-md-4 col-5 mt-sm-3 mt-2">
                                    <p>Mix Code</p>
                                    <h6>{{$orderDetail -> customer_product ?-> mix_code}}</h6>
                                </div>
                                <div class="col-md-3 col-7 mt-sm-3 mt-2">
                                    <p>Structural Ref.</p>
                                    <h6>{{$orderDetail -> structural_reference}}</h6>
                                </div>
                                <div class="col-md-5 col-5 mt-sm-3 mt-2">
                                    <p>Cube Mould Req.</p>
                                    <h6>{{$orderDetail -> order_cube_mould_display()}}</h6>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="row mt-2 mt-sm-0">
                                <div class="col">
                                    <p>Temp Control</p>
                                    <h6>{{$orderDetail -> order_temp_control_display()}}</h6>
                                </div>
                            </div>
                            <div class="row mt-2 mt-sm-0">
                                <div class="col">
                                    <p>Pumps</p>
                                    <h6>{{$orderDetail -> order_pumps_display()}}</h6>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row justify-content-center mt-sm-5 mt-3">
                    <div class="col-md-9 col-12">
                        {{-- Cancel and Re-schedule had no action behind them: only what works is shown. --}}
                        <div class="row justify-content-center">
                            <div class="col-md-4 col-6">
                                <a href="/edit/live-schedule/{{{$orderDetail -> id}}}">
                                    <button type="button" class="btn edit-btn btn-block">Edit</button>
                                </a>
                            </div>
                        </div>
                    </div>
                </div>

                @else
                <div class="loader"></div>
                @endif

            </div>
        </div>
    </div>
</div>


<script>

    var currentSelectedTruck = null;
    var map;
    var mapZoom = 8;
    var mapInitialized = false; // Flag to check if map is initialized
    var startMarker;
    var endMarker;
    var truckMarkers = [];
    var directionsService;
    var directionsRenderer;

    var truckImages = [];

    var startPosition = null;
    var endPosition = null;

    var truckDirectionService = null;
    var truckDirectionRenderer = null;

    var unsubscribe; // Variable to hold the Firestore unsubscribe function

    function scriptInitialization() {

        currentSelectedTruck = null;
        map = null;
        mapInitialized = false; // Flag to check if map is initialized
        startMarker = null;
        endMarker = null;
        truckMarkers = [];
        directionsService = null;
        directionsRenderer = null;

        startPosition = null;
        endPosition =  null;

        truckDirectionService = new google.maps.DirectionsService();
        truckDirectionRenderer = new google.maps.DirectionsRenderer({
            map: map,
            polylineOptions: {
                strokeColor: '#37009b',
                strokeWeight: 4,
            },
            suppressMarkers: true,
            preserveViewport : true
        });

        unsubscribe = null; // Variable to hold the Firestore unsubscribe function

        initMap();
    }

    // Step 4: Initialize the Map
    function initMap() {
        if (!mapInitialized) {
            mapInitialized = true;
            //Create google map
            map = new google.maps.Map(document.getElementById('map'), {
                zoom: mapZoom,
                mapId : 'LIVE_TRACKER_ORDER_MAP'
            });
            //Route setup
            directionsService = new google.maps.DirectionsService();
            directionsRenderer = new google.maps.DirectionsRenderer({
                map: map,
                polylineOptions: {
                    strokeColor: 'black',
                    strokeWeight: 4,
                },
                suppressMarkers: true,
                preserveViewport : true
            });
            // Start Point
            let startLat = "{{isset($start_point['latitude']) ? $start_point['latitude'] : null}}";
            let startLng = "{{isset($start_point['longitude']) ? $start_point['longitude'] : null}}";
            if (startLat && startLng) {
                startPosition = new google.maps.LatLng(startLat, startLng);
                if (startMarker) {
                    startMarker.position = (startPosition);
                } else {
                    // A marker with a with a URL pointing to a PNG.
                    var startPointImage = document.createElement("img");
                    startPointImage.src = "{{asset('assets/img/start_point_map.svg')}}";

                    startMarker = new google.maps.marker.AdvancedMarkerElement({
                        position: startPosition,
                        map: map,
                        title: "{{$start_point['name']}}",
                        content: startPointImage
                    });
                }
            }

            // End Point
            let endLat = "{{isset($end_point['latitude']) ? $end_point['latitude'] : null}}";
            let endLng = "{{isset($end_point['longitude']) ? $end_point['longitude'] : null}}";
            if (endLat && endLng) {
                endPosition = new google.maps.LatLng(endLat, endLng);
                if (endMarker) {
                    endMarker.position = (endPosition);
                } else {
                    // A marker with a with a URL pointing to a PNG.
                    var endPointImage = document.createElement("img");
                    endPointImage.src = "{{asset('assets/img/end_point_map.svg')}}";

                    endMarker = new google.maps.marker.AdvancedMarkerElement({
                        position: endPosition,
                        map: map,
                        title: "{{$end_point['name']}}",
                        content: endPointImage
                    });
                }
            }


            // Draw Route
            let request = {
                origin: startPosition,
                destination: endPosition,
                travelMode: google.maps.TravelMode.DRIVING
            };
            directionsService.route(request, (result, status) => {
                if (status == 'OK') {
                    directionsRenderer.setDirections(result);
                    // Fit the map to the bounds of the route
                    const bounds = new google.maps.LatLngBounds();
                    bounds.extend(startPosition);
                    bounds.extend(endPosition);
                    map.fitBounds(bounds);

                }
            });


        }
    }

    function startRealtimeTracking() {
        // Step 5: Fetch Data in Real-Time
        unsubscribe = myFirebaseDb.collection("{{ \App\Support\FirestoreCollections::driverLocations() }}").doc("orderId_" + "{{$orderDetail -> id}}").collection('drivers').onSnapshot((doc) => {
            if (true) {
                let data = doc;
                let index = -1;
                let driverIds = [];

                // Trucks
                data.forEach((truckDocument) => {
                        index = index + 1;
                        let truck = truckDocument.data();
                        if (!(truckImages.length > 0 && truckImages.length === data.size))
                        {
                            if (!truckImages || truckImages.length === 0) {
                                truckImages = [];
                            }

                            let truckImage = document.createElement('img');
                            truckImage.id = "Truck-" + index;
                            truckImage.src = "{{asset('assets/img/truck_icon.svg')}}";

                            let selectedTruckImage = document.createElement('img');
                            selectedTruckImage.id = "STruck-" + index;
                            selectedTruckImage.src = "{{asset('assets/img/selected_truck_icon.svg')}}";

                            truckImages.push({
                                image : truckImage,
                                selectedImage : selectedTruckImage
                            });

                        }
                    //Truck position
                        let truckLat = truck.transit_mixer_location.latitude;
                        let truckLng = truck.transit_mixer_location.longitude;
                        let truckPosition = new google.maps.LatLng(truckLat, truckLng);

                        const truckIndex = truckMarkers.findIndex(truckMarkerSingle => truckMarkerSingle.driver_id == truck.driver_id);
                        if (truckIndex != -1) {
                            truckMarkers[truckIndex].marker.position = (truckPosition);
                        } else {
                            let truckMarker = new google.maps.marker.AdvancedMarkerElement({
                                position: truckPosition,
                                map: map,
                                title: truck?.transit_mixer_detail?.truck_name + ", Plate No - " + truck?.transit_mixer_detail?.registration_no + ", Driver - " + truck?.driver_details?.name + " (" + truck?.current_activity + ")",
                                content : currentSelectedTruck === index ? truckImages[index].selectedImage : truckImages[index].image
                            });

                            // Add click event listener to marker
                            truckMarker.addListener('click', () => {


                                // Action to perform when marker is clicked
                                currentSelectedTruck = truckMarkers.findIndex(truckMarkerSingle => truckMarkerSingle.driver_id == truck.driver_id);
                                truckMarkers.forEach((currentTruck, idx) => {
                                    const currentTruckImages = truckImages && truckImages[idx];

                                    const newContent = currentSelectedTruck === idx
                                    ? currentTruckImages?.selectedImage
                                    : currentTruckImages?.image;
                                    if (newContent) {
                                    currentTruck.marker.content = newContent;
                                    }
                                });

                                updateMainPolyline(startPosition, endPosition, truckPosition, directionsService, directionsRenderer);

                            });

                            truckMarkers.push({
                                driver_id : truck.driver_id,
                                marker : truckMarker
                            });
                        }
                    driverIds.push(truck.driver_id);
                });

                if (currentSelectedTruck !== null && truckMarkers[currentSelectedTruck]) {
                    updateMainPolyline(startPosition, endPosition, truckMarkers[currentSelectedTruck].marker.position, directionsService, directionsRenderer);
                }

                //Remove deleted collection document of truck
                let deletedDocument = truckMarkers.findIndex(truckDocumentSingle => !driverIds.includes(truckDocumentSingle.driver_id));
                if (deletedDocument != -1)
                {
                    truckMarkers[deletedDocument].marker.setMap(null);
                    truckMarkers.splice(deletedDocument,1);
                }

            } else {
                console.log("No such document!");
            }
        });
    }

    function updateMainPolyline(startPosition, endPosition, truckPosition, directionsService, directionsRenderer) {

        // Draw Route
        let requestNew = {
            origin: startPosition,
            destination: endPosition,
            waypoints: [{ location: truckPosition }],
            travelMode: google.maps.TravelMode.DRIVING
        };
        directionsService.route(requestNew, (result, status) => {
            if (status == 'OK') {
                directionsRenderer.setDirections(result);
                updateTrucksPolyline(truckPosition, endPosition);
            }
        });

    }

    function updateTrucksPolyline(truckPosition, endPosition) {
        if (truckDirectionService && truckDirectionRenderer) {
            truckDirectionRenderer.setMap(null);
        }
        truckDirectionService = new google.maps.DirectionsService();
                truckDirectionRenderer = new google.maps.DirectionsRenderer({
                    map: map,
                    polylineOptions: {
                        strokeColor: '#37009b',
                        strokeWeight: 4,
                    },
                    suppressMarkers: true,
                    preserveViewport : true
                });
                // Draw Route
                let request = {
                    origin: truckPosition,
                    destination: endPosition,
                    travelMode: google.maps.TravelMode.DRIVING
                };
                truckDirectionService.route(request, (result, status) => {
                    if (status == 'OK') {
                        truckDirectionRenderer.setDirections(result);
                    }
                });

    }

    // ---- Order-wise tracking from the database (works without Firebase) -------------------------
    var orderTrackingUrl = "{{ route('web.liveOrder.tracking', $orderDetail->id) }}";
    var orderTrackingTimer = null;
    var orderTrackingFitted = false;
    var dbMarkers = {};
    var OT_STATES = {
        live:        ['GPS live', '#198754'],
        not_live:    ['Not live', '#b02a37'],
        no_position: ['No position yet', '#6c757d'],
        no_unit:     ['No GPS unit linked', '#b26a00'],
        no_truck:    ['Truck not found in the Optimizer', '#b26a00'],
        scheduled:   ['Scheduled', '#6c757d'],
        done:        ['Trip finished', '#6c757d'],
        past:        ['Not run', '#6c757d']
    };

    // "2027-09-01 08:30" -> "01 Sep, 08:30"
    function otDate(value) {
        if (!value) { return ''; }
        var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        var d = value.slice(0, 10).split('-');
        return d[2] + ' ' + months[parseInt(d[1], 10) - 1] + (d[0] !== String(new Date().getFullYear()) ? ' ' + d[0] : '') + ', ' + value.slice(11, 16);
    }

    function otEscape(value) {
        return String(value === null || value === undefined ? '' : value).replace(/[&<>"']/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }

    function otAgo(seconds) {
        if (seconds === null || seconds === undefined) { return '-'; }
        if (seconds < 60) { return seconds + ' sec ago'; }
        var minutes = Math.round(seconds / 60);
        if (minutes < 60) { return minutes + ' min ago'; }
        var hours = Math.floor(minutes / 60);
        if (hours < 48) { return hours + ' h ' + (minutes % 60) + ' min ago'; }
        return Math.floor(hours / 24) + ' days ago';
    }

    // ---- Geofences of the order's plant and project site: a circle around each saved location ----
    var geofenceShapes = [];
    var geofenceFitted = false;
    var GEOFENCE_COLORS = {plant: '#d97706', site: '#0f766e'};

    var geofenceTries = 0;

    function drawGeofences(geofences) {
        if (!map || typeof google === 'undefined') {
            // The map is created a moment after the popup opens: try again shortly.
            if (geofenceTries++ < 15) { setTimeout(function () { drawGeofences(geofences); }, 700); }
            return;
        }
        geofenceShapes.forEach(function (shape) { shape.setMap(null); });
        geofenceShapes = [];
        var bounds = new google.maps.LatLngBounds();
        (geofences || []).forEach(function (g) {
            var color = GEOFENCE_COLORS[g.kind] || '#555';
            var circle = new google.maps.Circle({
                map: map, center: {lat: g.lat, lng: g.lng}, radius: g.radius,
                strokeColor: color, strokeOpacity: 0.9, strokeWeight: 2, fillColor: color, fillOpacity: 0.15, clickable: true
            });
            var info = new google.maps.InfoWindow({content: '<strong>' + otEscape((g.kind === 'plant' ? 'Plant: ' : 'Site: ') + g.name) + '</strong><br>Geofence radius ' + g.radius + ' m'});
            circle.addListener('click', function (event) { info.setPosition(event.latLng); info.open(map); });
            geofenceShapes.push(circle);
            bounds.union(circle.getBounds());
        });
        var buttons = document.getElementById('orderGeofenceButtons');
        if (buttons) {
            buttons.innerHTML = geofenceShapes.length
                ? (geofences || []).map(function (g, i) {
                    return '<button type="button" class="btn export-btn btn-sm" onclick="zoomGeofence(' + i + ')">' + (g.kind === 'plant' ? 'Plant' : 'Site') + ' geofence: ' + otEscape(g.name) + ' (' + g.radius + ' m)</button>';
                }).join('') + '<button type="button" class="btn export-btn btn-sm" onclick="zoomGeofence(-1)">Show all</button>'
                : '';
        }
        if (geofenceShapes.length && !geofenceFitted) {
            geofenceFitted = true;
            // The popup has just opened: let the map take its size first, then show both geofences.
            setTimeout(function () {
                google.maps.event.trigger(map, 'resize');
                map.fitBounds(bounds, 40);
            }, 600);
        }
    }

    // Zoom the map to one geofence (or to all of them).
    function zoomGeofence(index) {
        if (!map || !geofenceShapes.length) { return; }
        var bounds = new google.maps.LatLngBounds();
        geofenceShapes.forEach(function (shape, i) { if (index < 0 || i === index) { bounds.union(shape.getBounds()); } });
        map.fitBounds(bounds, 40);
    }

    function renderOrderTracking(data) {
        drawGeofences(data.geofences);
        var body = document.getElementById('orderTrackingRows');
        if (!body) { return; }
        if (!data.trucks.length) {
            body.innerHTML = '<tr><td colspan="6" class="text-muted">No trucks on this order.</td></tr>';
            return;
        }
        body.innerHTML = data.trucks.map(function (t) {
            var state = OT_STATES[t.state] || OT_STATES.no_position;
            if (t.state === 'scheduled') { state = ['Scheduled for ' + otDate(t.plannedStart), state[1]]; }
            if (t.state === 'past') { state = ['Not run (planned ' + otDate(t.plannedStart) + ')', state[1]]; }
            return '<tr>'
                + '<td><strong>' + otEscape(t.truck) + '</strong>' + (t.driver ? '<div class="text-muted small">' + otEscape(t.driver) + '</div>' : '') + '</td>'
                + '<td>' + t.trip + ' <span class="text-muted small">of ' + t.trips + '</span></td>'
                + '<td>' + otEscape(t.stage || 'Not started') + (t.stageSource ? ' <span class="text-muted small">· ' + otEscape(({gps: 'GPS', admin: 'Dispatch', auto: 'Auto', driver: 'Driver'})[t.stageSource] || t.stageSource) + '</span>' : '') + '</td>'
                + '<td><span style="color:' + state[1] + '; font-weight: 600;">' + state[0] + '</span>' + (t.source === 'phone' ? ' <span class="text-muted small">· phone</span>' : '') + '</td>'
                + '<td>' + (t.speedKmh !== null ? t.speedKmh + ' km/h' : '-') + '</td>'
                + '<td>' + (t.recordedAt ? (t.ageSeconds > 86400 ? t.recordedAt.slice(0, 10) : t.recordedAt.slice(11, 19)) + '<div class="text-muted small">' + otAgo(t.ageSeconds) + '</div>' : '-') + '</td>'
                + '</tr>';
        }).join('');
        drawDbMarkers(data.trucks);
    }

    // The trucks on the map from the database. When Firestore already draws them, these are not drawn too.
    function drawDbMarkers(trucks) {
        if (!map || typeof google === 'undefined') { return; }
        if (truckMarkers.length > 0) {
            Object.keys(dbMarkers).forEach(function (id) { dbMarkers[id].map = null; });
            dbMarkers = {};
            return;
        }
        var seen = {};
        var bounds = new google.maps.LatLngBounds();
        var any = false;
        trucks.forEach(function (t) {
            if (t.lat === null || t.lng === null) { return; }
            var position = new google.maps.LatLng(t.lat, t.lng);
            var title = t.truck + (t.speedKmh !== null ? ' · ' + t.speedKmh + ' km/h' : '') + ' · ' + (t.state === 'live' ? (t.source === 'phone' ? 'driver phone live' : 'GPS live') : 'last seen ' + otAgo(t.ageSeconds));
            seen[t.tripId] = true;
            if (dbMarkers[t.tripId]) {
                dbMarkers[t.tripId].position = position;
                dbMarkers[t.tripId].title = title;
                dbMarkers[t.tripId].content.style.opacity = t.state === 'live' ? '1' : '0.5';
            } else {
                var icon = document.createElement('img');
                icon.src = "{{ asset('assets/img/truck_icon.svg') }}";
                icon.style.opacity = t.state === 'live' ? '1' : '0.5';
                dbMarkers[t.tripId] = new google.maps.marker.AdvancedMarkerElement({position: position, map: map, title: title, content: icon});
            }
            bounds.extend(position);
            any = true;
        });
        Object.keys(dbMarkers).forEach(function (id) {
            if (!seen[id]) { dbMarkers[id].map = null; delete dbMarkers[id]; }
        });
        if (any && !orderTrackingFitted) {
            if (startPosition) { bounds.extend(startPosition); }
            if (endPosition) { bounds.extend(endPosition); }
            map.fitBounds(bounds);
            orderTrackingFitted = true;
        }
    }

    function loadOrderTracking() {
        fetch(orderTrackingUrl, {headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (response) { return response.json(); })
            .then(renderOrderTracking)
            .catch(function (error) { console.log('Order tracking: ', error); });
    }

    // ---- Forecast against plan, and the Production Manager's decision on the proposed action ----
    var orderForecastUrl = "{{ route('web.liveOrder.forecast', $orderDetail->id) }}";

    // Minutes as text people read: 45 min, 3 h 20 min, 1 d 17 h 22 min.
    function ofHuman(minutes) {
        var m = Math.abs(Math.round(minutes));
        if (m < 60) { return m + ' min'; }
        var parts = [], d = Math.floor(m / 1440), h = Math.floor((m % 1440) / 60), r = m % 60;
        if (d) { parts.push(d + ' d'); }
        if (h) { parts.push(h + ' h'); }
        if (r) { parts.push(r + ' min'); }
        return parts.join(' ');
    }

    function ofTime(value) { return value ? value.slice(11) : '-'; }

    // Expected (planned) start to end against the actual start to end, with the difference: early, on time or late.
    function ofDiff(minutes, expected) {
        if (minutes === null || minutes === undefined) { return '<span class="text-muted">-</span>'; }
        var color = minutes > 10 ? '#d6293e' : (minutes < -10 ? '#198754' : '#6f6f6f');
        var text = Math.abs(minutes) <= 10 ? 'on time' : (minutes < 0 ? ofHuman(minutes) + ' early' : ofHuman(minutes) + ' late');
        return '<span style="color:' + color + '; font-weight: 600;">' + text + '</span>' + (expected ? ' <span class="text-muted small">(expected)</span>' : '');
    }

    function ofCompareRow(label, c) {
        var actual = c.actualStart ? ofTime(c.actualStart) + ' - ' + (c.actualEnd ? ofTime(c.actualEnd) : (c.expectedEnd ? ofTime(c.expectedEnd) + ' <span class="text-muted small">(expected)</span>' : '...')) : '<span class="text-muted">not started</span>';
        var duration = c.plannedMinutes !== undefined ? ofHuman(c.plannedMinutes) + (c.actualMinutes !== null && c.actualMinutes !== undefined ? ' / ' + ofHuman(c.actualMinutes) : '') : '';
        return '<tr><td>' + label + '</td><td>' + ofTime(c.plannedStart) + ' - ' + ofTime(c.plannedEnd) + '</td><td>' + actual + '</td><td>' + ofDiff(c.startDiffMinutes, false) + '</td><td>' + ofDiff(c.endDiffMinutes, c.endIsExpected) + '</td><td>' + duration + '</td></tr>';
    }

    function ofCompareTable(data) {
        if (!data.comparison) { return ''; }
        var rows = ofCompareRow('<b>Order</b>', data.comparison.order);
        data.comparison.trips.forEach(function (t) { rows += ofCompareRow(otEscape(t.truck) + ' &middot; trip ' + t.trip, t); });
        return '<p style="margin: 0 0 .25rem; font-weight: 600;">Planned and actual</p>'
            + '<p style="margin: 0 0 .5rem; font-size: 12.5px; color: #8a8a8a;">From the start of loading to the end of the last stage. Early or late is the actual time against the planned time; within ' + data.toleranceMinutes + ' min it is on time.</p>'
            + '<div class="table-responsive" style="margin-bottom: 1rem;"><table class="table general-table"><thead><tr><th>Trip</th><th>Planned</th><th>Actual</th><th>Start</th><th>End</th><th>Duration (planned / actual)</th></tr></thead><tbody>' + rows + '</tbody></table></div>';
    }

    function renderOrderForecast(data) {
        var box = document.getElementById('orderForecastBody');
        if (!box) { return; }
        // A trip that has not started yet shows only its plan, unless it is already late to start: then there is an action to decide on.
        if (data.status === 'not_started' && data.action === null) {
            box.innerHTML = '<span class="text-muted">No trip of this order has started yet. Planned finish ' + ofTime(data.originalFinish) + '.</span>' + '<div style="margin-top: 1rem;">' + ofCompareTable(data) + '</div>';
            return;
        }
        var late = data.delayMinutes > data.toleranceMinutes || (data.action !== null);
        var html = '<div class="wl-stats" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: .75rem; margin-bottom: 1rem;">'
            + '<div style="background:#F3F3F1; border-radius:12px; padding:.8rem 1rem;"><b style="display:block; font-size:20px;">' + ofTime(data.originalFinish) + '</b><span style="font-size:12px; color:#6f6f6f;">Original finish</span></div>'
            + '<div style="background:#F3F3F1; border-radius:12px; padding:.8rem 1rem;"><b style="display:block; font-size:20px;">' + ofTime(data.forecastFinish) + '</b><span style="font-size:12px; color:#6f6f6f;">Forecast finish</span></div>'
            + '<div style="background:#F3F3F1; border-radius:12px; padding:.8rem 1rem;"><b style="display:block; font-size:20px; color:' + (late ? '#d6293e' : '#198754') + ';">' + (data.delayMinutes > 0 ? '+' : (data.delayMinutes < 0 ? '-' : '')) + ofHuman(data.delayMinutes) + '</b><span style="font-size:12px; color:#6f6f6f;">Delay of the order</span></div>'
            + (data.worstTrip ? '<div style="background:#F3F3F1; border-radius:12px; padding:.8rem 1rem;"><b style="display:block; font-size:20px; color:' + (data.worstTrip.delayMinutes > data.toleranceMinutes ? '#d6293e' : '#198754') + ';">' + (data.worstTrip.delayMinutes > 0 ? '+' : (data.worstTrip.delayMinutes < 0 ? '-' : '')) + ofHuman(data.worstTrip.delayMinutes) + '</b><span style="font-size:12px; color:#6f6f6f;">Furthest behind: trip ' + data.worstTrip.trip + ' of ' + otEscape(data.worstTrip.truck) + '</span></div>' : '')
            + '</div>';
        html += ofCompareTable(data);
        if (data.whereLost.length) {
            html += '<p style="margin: 0 0 .25rem; font-weight: 600;">Where the time was lost</p><ul style="margin: 0 0 1rem; padding-left: 1.2rem;">'
                + data.whereLost.map(function (w) { return '<li>' + otEscape(w.label) + ': ' + ofHuman(w.minutes) + ' over plan</li>'; }).join('') + '</ul>';
        }
        if (data.action) {
            var d = data.action.decision;
            html += '<p style="margin: 0 0 .25rem; font-weight: 600;">Proposed action</p><p style="margin: 0 0 .5rem;">' + otEscape(data.action.text) + '</p>';
            if (data.impacts.length) {
                html += '<p style="margin: 0 0 .5rem; font-size: 12.5px; color: #6f6f6f;">Impact on other orders: ' + data.impacts.map(function (i) {
                    return 'order ' + otEscape(i.orderNo) + ' trip ' + i.trip + ' (' + ofHuman(i.lateMinutes) + ' late)';
                }).join(', ') + '</p>';
            }
            if (d) {
                html += '<p style="margin: 0 0 .5rem;"><span style="font-weight: 600; color:' + (d.status === 'approved' ? '#198754' : '#b02a37') + ';">' + (d.status === 'approved' ? 'Approved' : 'Rejected') + '</span> by '
                    + otEscape(d.by || '') + ' at ' + ofTime(d.at) + '. <span class="text-muted small">The schedule was not changed; Dispatch carries the action out.</span></p>';
            } else {
                html += '<p class="text-muted small" style="margin: 0 0 .5rem;">Waiting for the Production Manager.</p>';
            }
            if (data.canApprove) {
                html += '<button class="btn btn-success btn-sm" onclick="ofDecide(\'approved\')">Approve</button> <button class="btn export-btn btn-sm" onclick="ofDecide(\'rejected\')">Reject</button>';
            }
        } else {
            html += '<p class="text-muted" style="margin: 0;">No action needed: no trip is more than ' + data.toleranceMinutes + ' min behind its plan.</p>';
        }
        if (data.history && data.history.length) {
            html += '<p style="margin: 1rem 0 .25rem; font-weight: 600;">Decisions on this order</p><ul style="margin: 0; padding-left: 1.2rem; font-size: 13px;">'
                + data.history.map(function (h) {
                    return '<li><span style="font-weight: 600; color:' + (h.status === 'approved' ? '#198754' : '#b02a37') + ';">' + (h.status === 'approved' ? 'Approved' : 'Rejected') + '</span> by '
                        + otEscape(h.by || '') + ' at ' + (h.at ? h.at.slice(5, 16).replace('-', '/') : '') + ': <span class="text-muted">' + otEscape(h.text) + '</span></li>';
                }).join('') + '</ul>';
        }
        box.innerHTML = html;
        orderForecastData = data;
    }

    var orderForecastData = null;

    function loadOrderForecast() {
        fetch(orderForecastUrl, {headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (response) { return response.json(); })
            .then(renderOrderForecast)
            .catch(function (error) { console.log('Order forecast: ', error); });
    }

    function ofDecide(decision) {
        if (!orderForecastData || !orderForecastData.action) { return; }
        var error = document.getElementById('orderForecastError');
        error.style.display = 'none';
        fetch("{{ route('web.liveOrder.forecast.decide', $orderDetail->id) }}", {
            method: 'POST',
            headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': "{{ csrf_token() }}"},
            body: JSON.stringify({action_key: orderForecastData.action.key, decision: decision})
        }).then(function (response) {
            return response.json().then(function (data) { return {ok: response.ok, data: data}; });
        }).then(function (result) {
            if (!result.ok) { error.textContent = result.data.message || 'This could not be saved.'; error.style.display = 'block'; }
            if (result.data && result.data.trips) { renderOrderForecast(result.data); }
        }).catch(function (e) { error.textContent = 'This could not be saved.'; error.style.display = 'block'; });
    }

    // ---- Stages: Dispatch starts a trip, finishes its current stage or corrects a stage's times ----
    var orderStagesUrl = "{{ route('web.liveOrder.stages', $orderDetail->id) }}";
    var orderStagesData = null;
    var OS_SOURCES = {gps: 'GPS', admin: 'Dispatch', auto: 'Auto', driver: 'Driver'};
    var orderQcUrl = "{{ route('web.liveOrder.qcTechnician', $orderDetail->id) }}";

    // The QC technician of the order (shown when the customer asked for one, or one is assigned).
    function renderOrderQc() {
        var box = document.getElementById('orderQcBox');
        var qc = orderStagesData && orderStagesData.qc;
        if (!qc || (!qc.required && !qc.technicianId)) { box.style.display = 'none'; return; }
        box.style.display = 'flex';
        var options = '<option value="">Not assigned</option>' + qc.technicians.map(function (t) {
            return '<option value="' + t.id + '"' + (t.id === qc.technicianId ? ' selected' : '') + '>' + otEscape(t.name) + '</option>';
        }).join('');
        if (!orderStagesData.canAssignQc || qc.locked) {
            box.innerHTML = '<strong>QC technician:</strong> ' + (qc.technicianName ? otEscape(qc.technicianName) : '<span class="text-muted">not assigned yet</span>')
                + (qc.locked ? ' <span class="text-muted small">· the order is finished</span>' : '');
            return;
        }
        box.innerHTML = '<strong>QC technician:</strong> <select id="orderQcSelect" class="form-control d-inline-block" style="width: auto;">' + options + '</select> '
            + '<button class="btn btn-success btn-sm" onclick="saveOrderQc()">Save</button>'
            + (qc.technicians.length ? '' : ' <span class="text-muted small">No QC technician is set up for this company (Resources > Drivers, role QC technician).</span>');
    }

    function saveOrderQc() {
        var value = document.getElementById('orderQcSelect').value;
        fetch(orderQcUrl, {method: 'POST', headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': '{{ csrf_token() }}'},
            body: JSON.stringify({technician_id: value ? parseInt(value, 10) : null})})
            .then(function (response) { return response.json().then(function (data) { return {ok: response.ok, data: data}; }); })
            .then(function (result) {
                if (!result.ok) { osShow(result.data.message || 'This could not be saved.'); return; }
                osShow('');
                orderStagesData = result.data;
                renderOrderQc();
            })
            .catch(function () { osShow('This could not be saved.'); });
    }

    function osNow() {
        return orderStagesData ? orderStagesData.serverTime.slice(0, 16).replace(' ', 'T') : '';
    }

    function osShow(message) {
        var box = document.getElementById('orderStagesError');
        box.textContent = message || '';
        box.style.display = message ? 'block' : 'none';
    }

    function loadOrderStages() {
        fetch(orderStagesUrl, {headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (response) { return response.json(); })
            .then(function (data) { orderStagesData = data; renderOrderStages(); })
            .catch(function (error) { console.log('Order stages: ', error); });
    }

    function osSelected() {
        var select = document.getElementById('orderStagesJob');
        return orderStagesData.jobs.filter(function (j) { return j.type + ':' + j.id === select.value; })[0] || null;
    }

    function renderOrderStages() {
        if (!orderStagesData) { return; }
        renderOrderQc();
        var select = document.getElementById('orderStagesJob');
        var wanted = select.value;
        if (!select.options.length) {
            select.innerHTML = orderStagesData.jobs.map(function (j) {
                return '<option value="' + j.type + ':' + j.id + '">' + otEscape((j.type === 'pump' ? 'Pump ' : '') + j.name) + ' · trip ' + j.trip + '</option>';
            }).join('');
        }
        if (wanted) { select.value = wanted; }
        var job = osSelected();
        var rows = document.getElementById('orderStagesRows');
        var start = document.getElementById('orderStagesStart');
        if (!job) { rows.innerHTML = '<tr><td colspan="5" class="text-muted">No trips on this order.</td></tr>'; start.innerHTML = ''; return; }
        start.innerHTML = job.canStart
            ? '<input type="datetime-local" id="osStartAt" class="form-control d-inline-block" style="width: auto;" value="' + osNow() + '"> <button class="btn btn-success btn-sm" onclick="osSend(\'start\', null)">Start trip</button>'
            : (job.done ? '<span class="text-muted">Trip finished</span>' : '');
        if (job.type === 'truck' && !job.done) {
            start.innerHTML += ' <label class="mb-0 ml-2">Cleaning at</label> <select class="form-control d-inline-block" style="width: auto;" onchange="osSend(\'cleaning_place\', null, this.value)">'
                + '<option value="site"' + (job.cleaningPlace === 'site' ? ' selected' : '') + '>Site</option>'
                + '<option value="plant"' + (job.cleaningPlace === 'plant' ? ' selected' : '') + '>Plant</option></select>';
        }
        rows.innerHTML = job.stages.map(function (s) {
            var actual = s.actualStart ? s.actualStart.slice(11) + (s.actualEnd ? ' - ' + s.actualEnd.slice(11) + ' <span class="text-muted small">(' + s.minutes + ' min)</span>' : ' - ...') : '-';
            var action = '';
            if (s.state === 'current') {
                action = '<input type="datetime-local" id="osAt_' + s.key + '" class="form-control d-inline-block" style="width: auto;" value="' + osNow() + '"> <button class="btn btn-success btn-sm" onclick="osSend(\'finish\', \'' + s.key + '\')">Finish</button> ';
            }
            if (job.waiting && s.key === 'pouring') {
                action = '<span class="text-muted small">Waiting for the pump install. Pouring starts when it ends.</span>';
            }
            if (s.state !== 'pending') {
                action += '<button class="btn export-btn btn-sm" onclick="osEdit(\'' + s.key + '\')">Edit times</button>';
            }
            var readings = '';
            if (s.readings) {
                var r = s.readings;
                var parts = [];
                if (r.slumpMm !== null) { parts.push('Slump ' + r.slumpMm + ' mm'); }
                if (r.temperatureC !== null) { parts.push(r.temperatureC + ' °C'); }
                if (r.cubes !== null) { parts.push(r.cubes + ' cubes'); }
                if (r.remarks) { parts.push(otEscape(r.remarks)); }
                readings = '<div class="small text-muted">QC' + (r.recordedBy ? ' (' + otEscape(r.recordedBy) + ')' : '') + ': ' + parts.join(' · ') + '</div>';
            }
            return '<tr><td><strong>' + otEscape(s.label) + '</strong>' + (s.state === 'current' ? ' <span class="text-muted small">· now</span>' : '') + (job.waiting && s.key === 'pouring' ? ' <span class="text-muted small">· waiting for the pump</span>' : '') + readings + '</td>'
                + '<td>' + (s.plannedStart ? s.plannedStart.slice(11) + ' - ' + (s.plannedEnd || '').slice(11) : '-') + '</td>'
                + '<td>' + actual + '</td>'
                + '<td>' + (s.source ? otEscape(OS_SOURCES[s.source] || s.source) : '-') + '</td>'
                + '<td>' + action + '</td></tr>'
                + '<tr id="osEdit_' + s.key + '" style="display: none;"><td colspan="5">'
                + 'Start <input type="datetime-local" id="osEditStart_' + s.key + '" class="form-control d-inline-block" style="width: auto;" value="' + (s.actualStart ? s.actualStart.replace(' ', 'T') : '') + '"> '
                + 'Finish <input type="datetime-local" id="osEditEnd_' + s.key + '" class="form-control d-inline-block" style="width: auto;" value="' + (s.actualEnd ? s.actualEnd.replace(' ', 'T') : '') + '"> '
                + '<button class="btn btn-success btn-sm" onclick="osSend(\'correct\', \'' + s.key + '\')">Save</button></td></tr>';
        }).join('');
    }

    function osEdit(key) {
        var row = document.getElementById('osEdit_' + key);
        row.style.display = row.style.display === 'none' ? '' : 'none';
    }

    function osSend(action, stage, place) {
        var job = osSelected();
        if (!job) { return; }
        var body = {type: job.type, id: job.id, action: action, stage: stage, place: place || null};
        var value = function (id) { var el = document.getElementById(id); return el && el.value ? el.value.replace('T', ' ') : null; };
        if (action === 'start') { body.at = value('osStartAt'); }
        if (action === 'finish') { body.at = value('osAt_' + stage); }
        if (action === 'correct') { body.start = value('osEditStart_' + stage); body.end = value('osEditEnd_' + stage); }
        osShow('');
        fetch("{{ route('web.liveOrder.stages.update', $orderDetail->id) }}", {
            method: 'POST',
            headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': "{{ csrf_token() }}"},
            body: JSON.stringify(body)
        }).then(function (response) {
            return response.json().then(function (data) { return {ok: response.ok, data: data}; });
        }).then(function (result) {
            if (!result.ok) { osShow(result.data.message || 'This could not be saved.'); return; }
            orderStagesData = result.data;
            renderOrderStages();
            loadOrderTracking();
            loadOrderForecast();
        }).catch(function (error) { osShow('This could not be saved.'); console.log('Order stages: ', error); });
    }

    function startOrderTracking() {
        stopOrderTracking();
        loadOrderTracking();
        loadOrderStages();
        loadOrderForecast();
        orderTrackingTimer = setInterval(function () { loadOrderTracking(); loadOrderForecast(); }, 15000);
    }

    function stopOrderTracking() {
        if (orderTrackingTimer) { clearInterval(orderTrackingTimer); orderTrackingTimer = null; }
    }

    scriptInitialization();
    // Start tracking (database table and, when Firebase has them, the live markers) when the popup is shown
    $('#liveOrderTrackDetails').on('shown.bs.modal', function () {
        startOrderTracking();
        startRealtimeTracking();
        console.log('Order tracking started');
    });

    // Stop it when the popup is hidden
    $('#liveOrderTrackDetails').on('hidden.bs.modal', function () {
        stopOrderTracking();
        Object.keys(dbMarkers).forEach(function (id) { dbMarkers[id].map = null; });
        dbMarkers = {};
        if (unsubscribe) {
            unsubscribe();
            console.log('Firestore listener stopped');
        }
    });
</script>

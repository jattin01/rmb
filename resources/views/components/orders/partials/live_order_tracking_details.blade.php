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
                + '<td>' + otEscape(t.stage || 'Not started') + '</td>'
                + '<td><span style="color:' + state[1] + '; font-weight: 600;">' + state[0] + '</span></td>'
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
            var title = t.truck + (t.speedKmh !== null ? ' · ' + t.speedKmh + ' km/h' : '') + ' · ' + (t.state === 'live' ? 'GPS live' : 'last seen ' + otAgo(t.ageSeconds));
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

    function startOrderTracking() {
        stopOrderTracking();
        loadOrderTracking();
        orderTrackingTimer = setInterval(loadOrderTracking, 15000);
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

#!/usr/bin/env python3
"""
Builds public/api/driver/swagger/openapi.json: the spec of the driver app API (/api/driver/v1) of the RMB Optimizer.

The driver app is the AntFast Cash order driver app, so the Optimizer answers with the same JSON. The spec is the Cash
app's spec cut down to the endpoints the Optimizer has (openapi/driver-paths.json), with its own title, text and servers.
Run it again after every phase (add the new paths to driver-paths.json first):

    python openapi/build_driver_spec.py <path to the Cash app's public/api/driver/swagger/openapi.json>
"""
import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
PATHS = json.loads((ROOT / 'openapi' / 'driver-paths.json').read_text(encoding='utf8'))
OUT = ROOT / 'public' / 'api' / 'driver' / 'swagger' / 'openapi.json'

# Words of the Cash app that mean something else here.
TEXT = [
    ('Settings → Drivers', 'Drivers'),
    ('Settings -> Drivers', 'Drivers'),
    ('created by RMB admin', 'created on the Optimizer by RMB admin'),
]

DESCRIPTION = """The driver app API of the **RMB Optimizer**: truck drivers, pump operators and QC technicians.

It is the same driver app as the AntFast Cash order app, pointed at the Optimizer: same paths, same JSON. The app only
needs the Optimizer's address as its base URL.

**What the Optimizer does with it**
- A driver signs in with the phone number saved on his driver record (a code is sent to it).
- The trips shown are the ones the Optimizer scheduled for his truck or pump.
- Every stage the driver taps is saved on the trip (`actual_*` times) and changes the Live Schedule, the forecast and the
  Production Manager's decision.
- The phone's GPS points are used for a truck only when its GPS unit (Wialon) gives no position.

**Logins** (`GET /me` -> `role`, and `stages` = what the login may record; `null` = every stage)
- `driver` (truck) and `operator` (pump; the operator is the DCO, driver cum operator): every stage of their trips.
- `qc_technician`: plant `qc` and site `insp` of every trip of the orders Dispatch assigned to him, with slump, temperature, cubes and remarks (`/qc/trips`).
  He has no truck or pump of his own (`nextStep` = `qc_home`).
On a **truck** trip of an order that has a QC technician, the driver does not close plant `qc` or the site inspection `insp`: the technician does (an order with no technician: the driver closes every stage as before). A stage another login records has no button: `nextAction.kind` is `none`, `nextAction.waitingFor` names the login, and a tap answers
`403 STAGE_NOT_YOURS`. Dispatch can record any stage.

A **truck** cannot start pouring before the pump of its order is installed: the site inspection `insp` can end, but while the order's pump install is not complete the trip is at `currentStage.key = waiting_for_pump`, has no button (`nextAction.kind` is `none`, `nextAction.waitingFor` is `pump`) and a tap on `pouring` answers `409 WAITING_FOR_PUMP`. When the pump install ends, pouring starts by itself. An order with no pump job is not held. The pump job's `pouring` starts with the first truck that pours and ends with the last truck. The pump driver cannot end `pouring` earlier: while a truck of the order has not finished pouring the pump job has no button (`nextAction.waitingFor` is `truck`) and a tap answers `409 WAITING_FOR_TRUCK`.

**Not used by the Optimizer** (answered with an empty result so no screen breaks): cash on delivery, delivery note
signature, chat and support, hand over of a trip.

All times are `YYYY-MM-DDTHH:mm:ss` in the schedule timezone (Asia/Dubai). Errors are `{ "code": "...", "message": "..." }`;
a validation error also has `fields`. Show `message` to the driver as it is and branch on `code`.

> The sign-in code is not sent by SMS yet: outside production it is always `123456`.
"""


def qc_paths():
    """The QC technician's endpoints (they are not in the Cash app)."""
    err = {'description': 'Error', 'content': {'application/json': {'schema': {'$ref': '#/components/schemas/ErrorResponse'}}}}
    type_param = {'name': 'type', 'in': 'path', 'required': True, 'schema': {'type': 'string', 'enum': ['truck', 'pump']},
                  'description': 'The kind of trip (a truck trip and a pump job have their own ids).'}
    id_param = {'name': 'tripId', 'in': 'path', 'required': True, 'schema': {'type': 'integer'}}
    trip_out = {'description': 'The trip with `qc` (canAct, requiredReadings, truckNo, dnNumber, grade, mixCode, quantityM3).',
                'content': {'application/json': {'schema': {'type': 'object', 'properties': {
                    'trip': {'$ref': '#/components/schemas/TripDetail'}, 'alreadyDone': {'type': 'boolean'}}}}}}
    gps = {'at': {'type': 'string', 'description': 'When it was tapped (an offline tap), YYYY-MM-DDTHH:mm:ss.'},
           'latitude': {'type': 'number'}, 'longitude': {'type': 'number'}}
    return {
        '/qc/trips': {'get': {
            'operationId': 'get_qc_trips', 'summary': "Today's trips of the company (QC technician)", 'tags': ['QC technician'],
            'description': "Truck trips and pump jobs of the orders Dispatch assigned to this technician, for today, and trips still running. The ones waiting for him come first (`needsMe`). An order is given to him (or taken off him) by Dispatch: he gets a `qc_assigned` notification.",
            'parameters': [{'name': 'filter', 'in': 'query', 'schema': {'type': 'string', 'enum': ['needs_me', 'today', 'upcoming', 'done'], 'default': 'needs_me'}}],
            'responses': {'200': {'description': 'OK', 'content': {'application/json': {'schema': {'type': 'object', 'properties': {
                'filter': {'type': 'string'}, 'counts': {'type': 'object'},
                'trips': {'type': 'array', 'items': {'allOf': [{'$ref': '#/components/schemas/TripCard'},
                    {'type': 'object', 'properties': {'needsMe': {'type': 'boolean'}, 'mine': {'type': 'string', 'enum': ['now', 'later', 'done']}}}]}}}}}}},
                '403': err}}},
        '/qc/trips/{type}/{tripId}': {'get': {
            'operationId': 'get_qc_trip', 'summary': 'Trip detail for the QC technician', 'tags': ['QC technician'],
            'description': 'Order, truck number, DN number (null until the ERP link), grade / mix code, quantity, site and the stages with the readings recorded so far. The site, mix and customer are shown from the start.',
            'parameters': [type_param, id_param], 'responses': {'200': trip_out, '404': err}}},
        '/qc/trips/{type}/{tripId}/start': {'post': {
            'operationId': 'post_qc_trip_start', 'summary': 'Start the plant QC of a pump job', 'tags': ['QC technician'],
            'description': "A pump job starts with its plant QC, which is the technician's. A truck trip starts with loading (the driver's), so this is for pump jobs.",
            'parameters': [type_param, id_param],
            'requestBody': {'required': False, 'content': {'application/json': {'schema': {'type': 'object', 'properties': gps}}}},
            'responses': {'200': trip_out, '403': err, '404': err}}},
        '/qc/trips/{type}/{tripId}/stage': {'post': {
            'operationId': 'post_qc_trip_stage', 'summary': 'Finish plant QC or the site inspection, with the readings', 'tags': ['QC technician'],
            'description': 'Finishes `qc` or `insp` and starts the next stage. Only the current stage can be finished (`STAGE_MISMATCH`); any other stage is `403 STAGE_NOT_YOURS`. '
                           'At the site inspection of a **truck** trip `slumpMm` (0-300) and `temperatureC` (0-60) are required, `cubes` and `remarks` are optional (`422 VALIDATION_ERROR`, `fields`). '
                           'A truck whose order has a pump that is not installed yet finishes `insp` and waits (`waiting_for_pump`); pouring starts when the pump install ends. '
                           'Retry-safe: the same stage again is `200` with `alreadyDone: true` and no second reading.',
            'parameters': [type_param, id_param],
            'requestBody': {'required': True, 'content': {'application/json': {'schema': {'type': 'object', 'required': ['stage'], 'properties': {
                'stage': {'type': 'string', 'enum': ['qc', 'insp']},
                'slumpMm': {'type': 'number', 'example': 95}, 'temperatureC': {'type': 'number', 'example': 28.5},
                'cubes': {'type': 'integer', 'example': 6}, 'remarks': {'type': 'string', 'maxLength': 500}} | gps}}}},
            'responses': {'200': trip_out, '403': err, '404': err, '409': err, '422': err}}},
    }


def refs(node, found):
    if isinstance(node, dict):
        for k, v in node.items():
            if k == '$ref' and isinstance(v, str) and v.startswith('#/components/schemas/'):
                found.add(v.rsplit('/', 1)[1])
            else:
                refs(v, found)
    elif isinstance(node, list):
        for v in node:
            refs(v, found)


def reword(node):
    if isinstance(node, dict):
        return {k: reword(v) for k, v in node.items()}
    if isinstance(node, list):
        return [reword(v) for v in node]
    if isinstance(node, str):
        for a, b in TEXT:
            node = node.replace(a, b)
        return node
    return node


def main():
    src = Path(sys.argv[1])
    spec = json.loads(src.read_text(encoding='utf8'))

    paths = {p: spec['paths'][p] for p in PATHS if p in spec['paths']}
    missing = [p for p in PATHS if p not in spec['paths'] and not p.startswith('/qc/')]
    if missing:
        sys.exit('Not in the Cash spec: ' + ', '.join(missing))
    paths.update(qc_paths())

    # The schemas the kept paths use, and those they use in turn.
    need, todo = set(), set()
    refs(paths, todo)
    schemas = spec['components'].get('schemas', {})
    while todo:
        name = todo.pop()
        if name in need or name not in schemas:
            continue
        need.add(name)
        more = set()
        refs(schemas[name], more)
        todo |= more - need

    # The profile has more logins than the Cash app (QC technician) and says what each may record.
    profile = schemas.get('DriverProfile', {}).get('properties', {})
    if 'role' in profile:
        profile['role'] = {'type': 'string', 'enum': ['driver', 'operator', 'qc_technician']}
    profile['stages'] = {'type': 'array', 'nullable': True, 'items': {'type': 'string'}, 'description': 'The stages this login may record; null = every stage.'}

    tags = sorted({t for item in paths.values() for op in item.values() for t in op.get('tags', [])})
    order = [t['name'] for t in spec.get('tags', [])]
    out = {
        'openapi': spec['openapi'],
        'info': {'title': 'RMB Optimizer -- Driver API (v1)', 'version': '1.0.0', 'description': DESCRIPTION},
        'servers': [
            {'url': 'https://rmb.testingenv.co.in/api/driver/v1', 'description': 'Testing'},
            {'url': 'http://localhost/api/driver/v1', 'description': 'Local'},
        ],
        'security': spec.get('security', [{'bearerAuth': []}]),
        'tags': [t for t in spec.get('tags', []) if t['name'] in tags] + [{'name': 'QC technician', 'description': 'A separate login: plant QC and site inspection with slump, temperature, cubes and remarks.'}],
        'paths': reword(paths),
        'components': {
            'securitySchemes': spec['components'].get('securitySchemes', {}),
            'schemas': {n: reword(schemas[n]) for n in sorted(need)},
        },
    }
    OUT.parent.mkdir(parents=True, exist_ok=True)
    OUT.write_text(json.dumps(out, ensure_ascii=False, indent=2), encoding='utf8')
    ops = sum(len(v) for v in paths.values())
    print(f'{OUT}: {len(paths)} paths, {ops} operations, {len(need)} schemas')


if __name__ == '__main__':
    main()

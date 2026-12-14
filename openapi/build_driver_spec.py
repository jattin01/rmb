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

DESCRIPTION = """The driver app API of the **RMB Optimizer**: truck drivers and pump operators.

It is the same driver app as the AntFast Cash order app, pointed at the Optimizer: same paths, same JSON. The app only
needs the Optimizer's address as its base URL.

**What the Optimizer does with it**
- A driver signs in with the phone number saved on his driver record (a code is sent to it).
- The trips shown are the ones the Optimizer scheduled for his truck or pump.
- Every stage the driver taps is saved on the trip (`actual_*` times) and changes the Live Schedule, the forecast and the
  Production Manager's decision.
- The phone's GPS points are used for a truck only when its GPS unit (Wialon) gives no position.

**Not used by the Optimizer** (answered with an empty result so no screen breaks): cash on delivery, delivery note
signature, chat and support, hand over of a trip.

All times are `YYYY-MM-DDTHH:mm:ss` in the schedule timezone (Asia/Dubai). Errors are `{ "code": "...", "message": "..." }`;
a validation error also has `fields`. Show `message` to the driver as it is and branch on `code`.

> The sign-in code is not sent by SMS yet: outside production it is always `123456`.
"""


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
        # A pump job of the Optimizer has no installation stage (the Cash app's pump flow has).
        return {k: ([x for x in v if x != 'install'] if k == 'enum' and isinstance(v, list) else reword(v)) for k, v in node.items()}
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
    missing = [p for p in PATHS if p not in spec['paths']]
    if missing:
        sys.exit('Not in the Cash spec: ' + ', '.join(missing))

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
        'tags': [t for t in spec.get('tags', []) if t['name'] in tags] or [{'name': t} for t in tags],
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

#!/usr/bin/env python3
"""
Builds public/api/customer/swagger/openapi.json and its console page: the spec of the customer app API (/api/customer/v1) of
the RMB Optimizer.

The paths and fields are the AntFast Cash customer app's (orders, order details, live tracking, operations, quality check,
notifications, devices) for what the two have in common. What the Optimizer does not have is not in it: sign-up, KYC, payment,
wallet, ordering (orders go through the ERP). Run it again after a change of the API:

    python openapi/build_customer_spec.py
"""
import json
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
OUT_DIR = ROOT / 'public' / 'api' / 'customer' / 'swagger'
DRIVER_INDEX = ROOT / 'public' / 'api' / 'driver' / 'swagger' / 'index.html'

DESCRIPTION = """The customer app API of the **RMB Optimizer**: what a customer of RMB sees about his orders.

It has the same paths and fields as the AntFast Cash customer app for what the two have in common (sign-in, `me`, `home`,
`orders`, `orders/{id}`, `tracking`, `operations`, `quality-check`, `notifications`, `devices`), so the app can be built on the
same screens. It is a separate system with its own server, users, tokens and Firebase project.

**What the customer gets**
- Sign-in with the **mobile number saved on his customer record** (a code is sent to it). There is no sign-up, no password
  and no payment: customers come from RMB's ERP and orders are placed through RMB, not in the app (`access.canSubmitOrders`
  is `false`).
- His **own orders only** (another customer's order answers `404 ORDER_NOT_FOUND`).
- Each truck's **stage** (loading, quality check, on the way, site inspection, pouring, cleaning, return) with its times, the
  **forecast** (on time or late, and when it should finish), the **truck on the map** while it is on its trip, and its
  **arrival time** at the site.
- The **quality check**: slump, temperature, cubes and remarks recorded by the QC technician.
- **Notifications** and push: order scheduled, time changed, truck on the way, truck at the site, pouring started, running late,
  delivered.

**What the customer never gets:** the driver's name or phone (only the truck's number), another customer's order, a truck's
position outside its trip.

The words of the stages and of the order states come from `GET /app/config` and from the answers (`label`, `statusLabel`):
show them as they are. All times are `YYYY-MM-DDTHH:mm:ss` in the schedule timezone (Asia/Dubai). Errors are
`{ "code": "...", "message": "..." }`; a validation error also has `fields`. Branch on `code`.

> The sign-in code is not sent by SMS yet: outside production it is always `123456`.
"""

ERR = {'description': 'Error', 'content': {'application/json': {'schema': {'$ref': '#/components/schemas/Error'}}}}


def obj(props, required=None, **extra):
    out = {'type': 'object', 'properties': props}
    if required:
        out['required'] = required
    out.update(extra)
    return out


def s(type_='string', **kw):
    return {'type': type_, **kw}


def ref(name):
    return {'$ref': '#/components/schemas/' + name}


def ok(schema, description='OK'):
    return {'description': description, 'content': {'application/json': {'schema': schema}}}


def body(schema, required=True):
    return {'required': required, 'content': {'application/json': {'schema': schema}}}


ORDER_ID = {'name': 'orderId', 'in': 'path', 'required': True, 'schema': s('integer'), 'description': 'The order id (`orderId` of the order card).'}

SCHEMAS = {
    'Error': obj({'code': s(), 'message': s(), 'fields': obj({}, additionalProperties=s())}, ['code', 'message']),
    'OtpSent': obj({
        'verificationId': s(), 'maskedContact': s(example='•••••••500'), 'channel': s(enum=['sms']), 'expiresAt': s(),
        'maxAttempts': s('integer'), 'resendAfterSeconds': s('integer'), 'nextAction': obj({'type': s(enum=['verify_otp'])}),
    }),
    'Access': obj({
        'userType': s(enum=['user']), 'state': s(enum=['active']), 'canUseApp': s('boolean'), 'canCreateDraftOrders': s('boolean'),
        'canSubmitOrders': s('boolean'), 'canMakePayments': s('boolean'), 'blockedReason': s(nullable=True), 'blockedMessage': s(nullable=True),
        'nextStep': s(enum=['home']),
    }),
    'User': obj({
        'id': s(description='The customer id.'), 'name': s(description='The contact person (else the company).'), 'email': s(nullable=True),
        'phone': s(), 'company': s(), 'is_kyc_verified': s('boolean'), 'accountType': s(enum=['business']), 'kycStatus': s(enum=['not_required']),
        'avatarUrl': s(nullable=True), 'countryCode': s(nullable=True),
    }),
    'AuthResponse': obj({
        'user': ref('User'), 'accessToken': s(), 'refreshToken': s(), 'tokenType': s(example='Bearer'), 'nextStep': s(enum=['home']),
        'kyc': s(), 'accountState': s(), 'access': ref('Access'),
    }),
    'OrderCard': obj({
        'orderId': s(description='Use it in the paths. Not the ERP order number.'), 'orderNo': s(description='The order number the customer knows.'),
        'status': s(enum=['scheduled', 'delivering', 'completed', 'cancelled']), 'statusLabel': s(), 'grade': s(description='The mix code.'),
        'location': s(description='The site.'), 'projectName': s(), 'timeSlot': s(example='8:00 AM - 12:00 PM'), 'volume': s(example='60 m³'),
        'date': s(example='2026-12-16'), 'amount': s('number', nullable=True), 'delivered': s('number'), 'total': s('number'), 'imageUrl': s(nullable=True),
        'paymentStatus': s(enum=['not_required']), 'isDraft': s('boolean'), 'trucks': s('integer'), 'pump': s('boolean'),
    }),
    'Stage': obj({
        'code': s(description='not_started, loading, qc, travel, insp, waiting_pump (the truck finished the site inspection and waits for the pump install), pouring, cleaning, return, waiting, completed; a pump: pump_qc ... pump_return.'),
        'label': s(description='What to show the customer.'), 'progress': s('integer', description='0-100.'),
    }),
    'StageRow': obj({
        'key': s(), 'label': s(), 'state': s(enum=['done', 'current', 'pending']), 'plannedStart': s(nullable=True), 'plannedEnd': s(nullable=True),
        'actualStart': s(nullable=True), 'actualEnd': s(nullable=True),
    }),
    'TripSummary': obj({
        'type': s(enum=['truck', 'pump']), 'tripNo': s('integer'), 'vehicle': obj({'number': s()}), 'quantityM3': s('number', nullable=True),
        'stage': ref('Stage'), 'stages': {'type': 'array', 'items': ref('StageRow')},
    }),
    'Forecast': obj({
        'status': s(enum=['not_started', 'on_time', 'delayed']), 'delayMinutes': s('integer'), 'originalFinish': s(nullable=True),
        'forecastFinish': s(nullable=True), 'message': s(),
    }),
    'OrderDetail': {'allOf': [ref('OrderCard'), obj({
        'project': obj({'id': s(), 'name': s()}), 'siteAccess': s(nullable=True), 'invoice': s(nullable=True), 'invoiceStatus': s(),
        'technicianRequired': s('boolean'), 'nextScreen': s(), 'forecast': {'allOf': [ref('Forecast')], 'nullable': True},
        'stages': {'type': 'array', 'items': ref('TripSummary'), 'description': 'Every pump job of the order first, with its own stages, then every truck trip with its seven stages (`type` is `pump` or `truck`).'},
    })]},
    'TrackingTruck': obj({
        'tripNo': s('integer'), 'vehicle': obj({'number': s()}), 'quantityM3': s('number'), 'stage': ref('Stage'), 'truckVisible': s('boolean'),
        'currentLocation': obj({'latitude': s('number'), 'longitude': s('number'), 'updatedAt': s()}, nullable=True),
        'estimatedArrival': s(nullable=True, description='When the truck is at the site: its time once it is there, else the plan moved by the delay.'),
        'distanceToSiteKm': s('number', nullable=True), 'isEstimated': s('boolean'), 'delivered': s('boolean'),
        'speedKmh': s('integer', nullable=True), 'lastSeenSeconds': s('integer', nullable=True), 'source': s(nullable=True, enum=['wialon', 'phone']),
    }),
    'Tracking': obj({
        'orderId': s(), 'orderNo': s(), 'deliveryStatus': s(enum=['Scheduled', 'In Progress', 'Completed']), 'driver': s(nullable=True, description='Always null: the driver is not shown.'),
        'vehicle': obj({'number': s()}, nullable=True), 'truckVisible': s('boolean'), 'truckHiddenNote': s(nullable=True),
        'currentLocation': obj({'latitude': s('number'), 'longitude': s('number'), 'updatedAt': s()}, nullable=True),
        'destination': obj({'latitude': s('number'), 'longitude': s('number')}, nullable=True), 'estimatedArrival': s(nullable=True), 'mapImageUrl': s(nullable=True),
        'isEstimated': s('boolean'), 'source': s(enum=['schedule', 'gps']), 'currentStage': ref('Stage'), 'pouringUntil': s(nullable=True),
        'deliveredQuantity': s('number'), 'totalQuantity': s('number'), 'trips': obj({'total': s('integer'), 'completed': s('integer'), 'active': s('integer')}),
        'firstLoadingAt': s(nullable=True), 'completedAt': s(nullable=True), 'status': s(), 'lastSeenSeconds': s('integer', nullable=True),
        'distanceToSiteKm': s('number', nullable=True), 'speedKmh': s('integer', nullable=True),
        'tracking': obj({'active': s('boolean'), 'intervalSeconds': s('integer', description='Poll this screen this often while a truck is on its way.')}),
        'forecast': {'allOf': [ref('Forecast')], 'nullable': True},
        'pumps': {'type': 'array', 'items': obj({'name': s(), 'stage': s(), 'label': s(), 'startedAt': s(nullable=True), 'installedAt': s(nullable=True)})},
        'trucks': {'type': 'array', 'items': ref('TrackingTruck')}, 'nearSiteKm': s('number'),
    }),
    'Operations': obj({
        'orderId': s(), 'deliveryStatus': s(), 'siteProgress': obj({'checkpoint': s(), 'startedAt': s(nullable=True), 'completedAt': s(nullable=True)}),
        'resources': {'type': 'array', 'items': obj({'id': s(), 'type': s(enum=['truck', 'pump', 'technician']), 'label': s(), 'status': s(), 'sequence': s('integer'), 'eta': s(nullable=True)})},
        'imageUrl': s(nullable=True), 'isEstimated': s('boolean'), 'source': s(), 'status': s(),
    }),
    'QualityCheck': obj({
        'orderId': s(), 'status': s(enum=['pending', 'verified']),
        'checkpoints': {'type': 'array', 'items': obj({'name': s(example='Site inspection · trip 1'), 'status': s(), 'checkedAt': s(), 'note': s(nullable=True, example='Slump 95 mm · 28.5 °C · 6 cubes taken')})},
        'checkedBy': s(nullable=True),
    }),
    'Notification': obj({
        'id': s(), 'title': s(), 'message': s(), 'date': s(), 'isRead': s('boolean'),
        'category': s(enum=['order_scheduled', 'time_changed', 'truck_on_the_way', 'truck_arrived', 'pouring_started', 'delayed', 'delivered']), 'orderId': s(nullable=True),
    }),
}


def paths():
    p = {}
    p['/app/config'] = {'get': {
        'operationId': 'get_app_config', 'summary': 'App config: versions, the words of the stages', 'tags': ['App'], 'security': [],
        'description': 'Public. The stage names and the order states the customer sees, the app versions, the support phone and `canPlaceOrders` (false).',
        'responses': {'200': ok(obj({'versions': obj({}), 'supportPhone': s(nullable=True), 'stages': obj({}), 'orderStatus': obj({}), 'tabs': {'type': 'array', 'items': s()},
                                     'trackingIntervalSeconds': s('integer'), 'canPlaceOrders': s('boolean')}))}}}
    p['/auth/sign-in'] = {'post': {
        'operationId': 'post_sign_in', 'summary': 'Sign In: send the code', 'tags': ['Authentication'], 'security': [],
        'description': 'Sends a 6-digit code to the mobile number saved on a **customer** of RMB. `404 CUSTOMER_NOT_FOUND` when the number is not a customer, `403 ACCOUNT_INACTIVE`, `429 TOO_MANY_REQUESTS`.',
        'requestBody': body(obj({'identifier': s(example='5001234500', description='The mobile number (the field of the Cash app). `phone` is accepted too.'), 'phone': s(description='Same as identifier.'), 'countryCode': s()})),
        'responses': {'200': ok(ref('OtpSent')), '403': ERR, '404': ERR, '422': ERR, '429': ERR}}}
    p['/auth/sign-in/resend-otp'] = {'post': {
        'operationId': 'post_resend_otp', 'summary': 'Sign In: send a new code', 'tags': ['Authentication'], 'security': [],
        'description': 'After `resendAfterSeconds` (`429 RESEND_TOO_SOON` before that).',
        'requestBody': body(obj({'verificationId': s()}, ['verificationId'])), 'responses': {'200': ok(ref('OtpSent')), '422': ERR, '429': ERR}}}
    p['/auth/sign-in/verify-otp'] = {'post': {
        'operationId': 'post_verify_otp', 'summary': 'Sign In: enter the code', 'tags': ['Authentication'], 'security': [],
        'description': 'Answers with the tokens. A sign-in replaces the older tokens of the customer (one phone at a time). `422 INVALID_OTP` (with `attemptsRemaining`), `OTP_EXPIRED`, `OTP_ATTEMPTS_EXCEEDED`. Testing: the code is `123456`.',
        'requestBody': body(obj({'verificationId': s(), 'otp': s(example='123456'), 'device': obj({'token': s(description='The Firebase push token.'), 'platform': s(enum=['android', 'ios']), 'name': s(), 'appVersion': s()})}, ['verificationId', 'otp'])),
        'responses': {'200': ok(ref('AuthResponse')), '403': ERR, '422': ERR}}}
    p['/auth/refresh'] = {'post': {
        'operationId': 'post_refresh', 'summary': 'Refresh the access token', 'tags': ['Authentication'], 'security': [],
        'description': 'The refresh token works once; the answer has new tokens. `401 SESSION_EXPIRED`: sign in again.',
        'requestBody': body(obj({'refreshToken': s()}, ['refreshToken'])), 'responses': {'200': ok(ref('AuthResponse')), '401': ERR, '403': ERR}}}
    p['/auth/sign-out'] = {'post': {
        'operationId': 'post_sign_out', 'summary': 'Profile: Sign out', 'tags': ['Authentication'],
        'requestBody': body(obj({'refreshToken': s(), 'deviceToken': s()}), False), 'responses': {'200': ok(obj({'success': s('boolean')}))}}}
    p['/me'] = {'get': {'operationId': 'get_me', 'summary': 'Profile: the signed-in customer', 'tags': ['Profile'],
                        'responses': {'200': ok({'allOf': [ref('User'), obj({'hasEmail': s('boolean'), 'kyc': s(), 'isKycVerified': s('boolean'), 'access': ref('Access')})]}), '401': ERR}}}
    p['/home'] = {'get': {'operationId': 'get_home', 'summary': 'Home: the orders that are scheduled or on their way', 'tags': ['Home'],
                          'responses': {'200': ok(obj({'userName': s(), 'companyName': s(), 'activeOrders': {'type': 'array', 'items': ref('OrderCard')}, 'unreadNotifications': s('integer')}))}}}
    p['/orders'] = {'get': {
        'operationId': 'get_orders', 'summary': 'My Orders: list', 'tags': ['Orders'],
        'description': 'The orders of the customer, newest first. `status`: `today`, `upcoming`, `active` (scheduled or delivering), `completed`, `cancelled`, `all`.',
        'parameters': [{'name': 'status', 'in': 'query', 'schema': s(enum=['today', 'upcoming', 'active', 'completed', 'cancelled', 'all'], default='all')},
                       {'name': 'query', 'in': 'query', 'schema': s(), 'description': 'Order number, site or project.'},
                       {'name': 'page', 'in': 'query', 'schema': s('integer', default=1)}, {'name': 'pageSize', 'in': 'query', 'schema': s('integer', default=20, maximum=50)}],
        'responses': {'200': ok(obj({'items': {'type': 'array', 'items': ref('OrderCard')}, 'page': s('integer'), 'pageSize': s('integer'), 'total': s('integer'), 'isEmpty': s('boolean')})), '422': ERR}}}
    p['/orders/{orderId}'] = {'get': {
        'operationId': 'get_order', 'summary': 'Order Details / Status', 'tags': ['Orders'], 'parameters': [ORDER_ID],
        'description': 'The card, the project, the **forecast** and **every truck trip with its seven stages** (done, current, pending, with times).',
        'responses': {'200': ok(ref('OrderDetail')), '404': ERR}}}
    p['/orders/{orderId}/tracking'] = {'get': {
        'operationId': 'get_order_tracking', 'summary': 'Live Tracking', 'tags': ['Orders'], 'parameters': [ORDER_ID],
        'description': ('One row per truck and per pump, and the truck the screen follows at the top level. The truck is on the map (`truckVisible`) only while it is on its trip. '
                        '`estimatedArrival` is the time the truck is at the site: the real time once it is there, else the plan moved by the delay (`isEstimated`). '
                        'Poll every `tracking.intervalSeconds` while a truck is on its way. The driver is never in the answer.'),
        'responses': {'200': ok(ref('Tracking')), '404': ERR}}}
    p['/orders/{orderId}/operations'] = {'get': {
        'operationId': 'get_order_operations', 'summary': 'Site Checkpoint / Pouring / Assigned Resources', 'tags': ['Orders'], 'parameters': [ORDER_ID],
        'description': 'The trucks, pumps and QC technician of the order and how far the work on the site is.', 'responses': {'200': ok(ref('Operations')), '404': ERR}}}
    p['/orders/{orderId}/quality-check'] = {'get': {
        'operationId': 'get_order_quality_check', 'summary': 'QC Checkpoint', 'tags': ['Quality Control'], 'parameters': [ORDER_ID],
        'description': 'What the QC technician recorded at plant QC and at the site inspection: slump, temperature, cubes and remarks. `pending` until the first record.',
        'responses': {'200': ok(ref('QualityCheck')), '404': ERR}}}
    p['/notifications'] = {'get': {
        'operationId': 'get_notifications', 'summary': 'Notifications: load', 'tags': ['Notifications'],
        'parameters': [{'name': 'page', 'in': 'query', 'schema': s('integer')}, {'name': 'pageSize', 'in': 'query', 'schema': s('integer', maximum=50)}],
        'responses': {'200': ok(obj({'items': {'type': 'array', 'items': ref('Notification')}, 'unreadCount': s('integer'), 'isEmpty': s('boolean'), 'total': s('integer')}))}}}
    p['/notifications/mark-all-read'] = {'post': {'operationId': 'post_mark_all_read', 'summary': 'Notifications: Mark all read', 'tags': ['Notifications'],
                                                  'responses': {'200': ok(obj({'success': s('boolean'), 'marked': s('integer')}))}}}
    p['/notifications/{notificationId}'] = {'patch': {
        'operationId': 'patch_notification', 'summary': 'Notifications: open one notification', 'tags': ['Notifications'],
        'parameters': [{'name': 'notificationId', 'in': 'path', 'required': True, 'schema': s('integer')}],
        'responses': {'200': ok(obj({'success': s('boolean'), 'id': s(), 'isRead': s('boolean')})), '404': ERR}}}
    p['/devices'] = {
        'post': {'operationId': 'post_device', 'summary': 'Push notifications: register this device', 'tags': ['Notifications'],
                 'requestBody': body(obj({'token': s(), 'platform': s(enum=['android', 'ios']), 'name': s(), 'appVersion': s()}, ['token'])),
                 'responses': {'200': ok(obj({'id': s(), 'platform': s(nullable=True), 'registered': s('boolean')})), '422': ERR}},
        'delete': {'operationId': 'delete_device', 'summary': 'Push notifications: stop notifying this device', 'tags': ['Notifications'],
                   'requestBody': body(obj({'token': s()}, ['token'])), 'responses': {'200': ok(obj({'success': s('boolean')})), '422': ERR}}}
    return p


def build_spec():
    tags = [('App', 'Launch-time configuration.'), ('Authentication', 'Code sign-in to the mobile number saved on the customer. No passwords, no sign-up.'),
            ('Profile', 'The signed-in customer.'), ('Home', 'The orders that are scheduled or on their way.'),
            ('Orders', 'My orders, their stages and forecast, live tracking and the site operations.'), ('Quality Control', 'Slump, temperature, cubes and remarks recorded by the QC technician.'),
            ('Notifications', 'The notification list and push devices.')]
    return {
        'openapi': '3.0.3',
        'info': {'title': 'RMB Optimizer -- Customer API (v1)', 'version': '1.0.0', 'description': DESCRIPTION},
        'servers': [{'url': 'https://rmb.testingenv.co.in/api/customer/v1', 'description': 'Testing'}, {'url': 'http://localhost/api/customer/v1', 'description': 'Local'}],
        'security': [{'bearerAuth': []}],
        'tags': [{'name': n, 'description': d} for n, d in tags],
        'paths': paths(),
        'components': {'securitySchemes': {'bearerAuth': {'type': 'http', 'scheme': 'bearer', 'description': 'The `accessToken` of sign-in.'}}, 'schemas': SCHEMAS},
    }


def build_console():
    """The Swagger console page: the driver console with its words changed (it loads the same vendored Swagger UI files)."""
    html = DRIVER_INDEX.read_text(encoding='utf8')
    for a, b in [
        ('RMB Optimizer — Driver API v1', 'RMB Optimizer — Customer API v1'), ('RMB Optimizer Driver API', 'RMB Optimizer Customer API'),
        ('/api/driver/swagger/openapi.json', '/api/customer/swagger/openapi.json'), ('/api-docs/spec/driver', '/api-docs/spec/customer'),
        ('/api/driver/v1', '/api/customer/v1'), ('Driver API: signed in', 'Customer API: signed in'),
        ('RMB Optimizer Driver API docs ready.', 'RMB Optimizer Customer API docs ready.'),
        ('/auth\\/(verify-otp|refresh)$/', '/auth\\/(sign-in\\/verify-otp|refresh)$/'),
        ('47 operations expanded', '20 operations expanded'),
    ]:
        html = html.replace(a, b)
    # The intro and the quick start.
    start = html.index('<p class="console__desc">')
    end = html.index('</p>', start) + 4
    html = html[:start] + ('<p class="console__desc">\n          Console for testing the customer app API of the RMB Optimizer: a customer signs in with his mobile number and sees his orders, '
                           'the stage of each truck, the forecast, the truck on the map and notifications. The same paths and JSON as the AntFast Cash customer app. '
                           'Bearer token required on everything except <code>/app/config</code> and <code>/auth/*</code> (sign-out needs it).\n        </p>') + html[end:]
    start = html.index('<div class="console__panel-note">', html.index('Quick start'))
    end = html.index('</div>', start) + 6
    html = html[:start] + ('<div class="console__panel-note">\n          <code style="color:var(--accent);">auth/sign-in</code> with the mobile number of a customer →\n'
                           '          <code style="color:var(--accent);">auth/sign-in/verify-otp</code> with code <code style="color:var(--accent);">123456</code>\n'
                           '          (testing / local only). The token is put into <strong>Authorize</strong> for you. Then <code style="color:var(--accent);">orders</code>.\n        </div>') + html[end:]
    html = html.replace('/api/driver/swagger/swagger-ui', '/api/driver/swagger/swagger-ui')   # the vendored Swagger UI files stay in the driver folder
    return html


def main():
    OUT_DIR.mkdir(parents=True, exist_ok=True)
    spec = build_spec()
    (OUT_DIR / 'openapi.json').write_text(json.dumps(spec, ensure_ascii=False, indent=2), encoding='utf8')
    (OUT_DIR / 'index.html').write_text(build_console(), encoding='utf8')
    ops = sum(len(v) for v in spec['paths'].values())
    print(f"{OUT_DIR}: {len(spec['paths'])} paths, {ops} operations, {len(spec['components']['schemas'])} schemas")


if __name__ == '__main__':
    main()

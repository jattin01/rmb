# RMB Optimizer — Driver App API (`/api/driver/v1`)

For the app team. This is the **same driver app as the AntFast Cash Order app**, pointed at the **RMB Optimizer**. The paths and the JSON are the same as the Cash app's driver API, so the app code stays the same. What you change is the address, the Firebase files and a few switches (see section 2).

| | |
|---|---|
| Base URL (testing) | `https://rmb.testingenv.co.in/api/driver/v1` |
| Live docs (Swagger) | `https://rmb.testingenv.co.in/api-docs/driver` |
| Spec (OpenAPI 3) | `https://rmb.testingenv.co.in/api/driver/swagger/openapi.json` |
| Auth | `Authorization: Bearer <accessToken>` on everything except `app/config` and `auth/*` (`auth/sign-out` needs it) |
| Body | JSON (photos: `multipart/form-data`). Send `Accept: application/json` |
| Times | `YYYY-MM-DDTHH:mm:ss` in the **schedule timezone (Asia/Dubai)**, no offset. A time you send **with** an offset is converted |
| Errors | `{ "code": "STAGE_MISMATCH", "message": "Text to show", ...extra }`. Validation: `code: VALIDATION_ERROR` + `fields: { field: message }`. Show `message` as it is, branch on `code` |

The Cash app's own driver docs (flows, screens → calls) are valid for this app too; this page lists what is **different** in the Optimizer.

## 1. What the Optimizer is

The Optimizer schedules the concrete deliveries (orders → trips on mixers and pumps) and keeps the live schedule. The driver app is where a driver **sees his trips and reports what happens**. Every stage the driver taps is saved on the trip and shows in the dispatcher's Live Schedule and in the forecast at once.

## 2. What to change in the app (checklist)

1. **Base URL** → `https://rmb.testingenv.co.in/api/driver/v1`.
2. **App ID / bundle ID** `com.rmbreadymix.driver` (Android and iOS). Use a **different** ID from the Cash app's driver app.
3. **Firebase**: use the files of the new project **RMB Optimizer** (`rmb-optimizer`) — `google-services.json` and `GoogleService-Info.plist`. Remove the Cash app's Firebase files. Keep the file names as they are.
4. **Nothing else in the screens.** The server tells the app what to show:
   - `GET app/config` → the stages and their button texts (`stages.truck`, `stages.pump`), `podRequired: false`, `plantConfirms: false`, GPS interval (`locationIntervalSeconds`, 20 s) and batch size (`locationBatchMax`, 100).
   - Every trip has `nextAction` (`start` / `finish_stage` / `none`): this is the big button. Don't hard-code the order of the stages. Send `nextAction.stage` to `POST trips/{id}/stage`.
5. Keep the screens of the Cash app that the Optimizer does not use (cash on delivery, signature, chat, support, hand over) **working without a crash**: they are never shown for an Optimizer trip, but the endpoints exist and answer (see section 5).

## 3. Sign-in (phone + code)

```
POST auth/send-otp      {"phone": "0501234567", "countryCode": "+971"}   → verificationId
POST auth/verify-otp    {"verificationId": "...", "otp": "123456", "device": {"token": "<FCM token>", "platform": "android", "name": "Pixel 7", "appVersion": "1.0.0"}}
                        → accessToken, refreshToken, driver, vehicles, nextStep
POST auth/refresh       {"refreshToken": "..."}      on any 401: replace BOTH tokens
POST auth/sign-out
```

- The number must be a driver created on the Optimizer (Resources → Drivers). It is found in every form (`+971…`, `00971…`, `0…`, plain).
- `nextStep`: `home` (the truck / pump is chosen from the trips) · `select_vehicle` (`GET vehicles`, `POST vehicles/select`) · `no_vehicle` ("No truck assigned. Contact RMB admin.").
- **Test code:** SMS is not connected yet, so outside production the code is always **`123456`**. In production the code is random and an SMS provider has to be chosen first.
- Limits: 5 codes per number per 10 minutes, 5 wrong tries per code, a new code after 30 s.
- One phone session at a time: a new sign-in logs the older phone out.

## 4. A day of a driver

```
home                       header, active trip, next trip, today's counters, unread badge
trips?filter=today|upcoming|done|all     tabs, badge numbers in `counts`
trips/{id}                 detail: stages, next action, site (after loading), pickup (plant)
POST trips/{id}/accept | decline {reason}       decline tells Dispatch
POST trips/{id}/start      truck: starts loading · pump: starts getting ready (also accepts the trip)
POST trips/{id}/stage      {"stage": "<nextAction.stage>", "at": "...", "latitude": .., "longitude": ..}
POST location              {"points": [{"latitude", "longitude", "speed" (m/s), "heading", "accuracy", "recordedAt"}]}
```

- **Truck stages:** `loading → qc → travel → insp → pouring → cleaning → return` (cleaning can be at the plant: then `return` comes before `cleaning`; follow `stages[]`).
- **Pump stages:** `qc → travel → insp → install → pouring → cleaning → return`. The pump is installed at the site (`install`) before it pumps. Trucks have no `install` stage.
- Only the **current** stage can be finished (`409 STAGE_MISMATCH` with `currentStage`). The same stage again answers `200 {"alreadyDone": true}`. Closing a stage starts the next one.
- **No time rules:** the driver may tap at any time (the button is always enabled while there is something to do). The dispatcher checks the times. `nextAction.enabled` is `true`.
- **Offline:** queue `start`, `stage`, `accept`, `decline` with the time the driver tapped as `at` (up to 12 h old). A time in the future is replaced by the server time.
- **GPS:** keep `tracking.active` in mind (`home`, `start`, `stage`, `location` return it): send points every `intervalSeconds` while it is `true`. The server keeps every point; the phone is shown as the vehicle's position **only when the truck's GPS unit (Wialon) gives none**. `autoFinishedStages` is always `[]`: the Optimizer never closes a stage from the phone's points.
- The **site, the customer and the mix** are given **after loading** (`siteRevealed`); before that only `pickup` (the plant).
- One running trip per vehicle (`409 ANOTHER_TRIP_ACTIVE`). A trip of another of the driver's vehicles: `start` switches to it.

### The logins of the app (`me` -> `role`)

| `role` | Who | What he records (`stages`) |
|---|---|---|
| `driver` | truck driver | every stage of his trips |
| `operator` | pump operator (at RMB the DCO: drives the pump, installs it, pumps) | every stage of the pump job |
| `qc_technician` | the quality team: plant QC and site inspection | `qc`, `insp` (see below) |

- `me` and `auth/verify-otp` give `role` and `stages` (`null` = every stage). Admin sets the role of a driver (Drivers -> Role) and the operator of a pump (Pumps -> Operator Name).
- **Truck trip with a QC technician:** when the order has a technician assigned (Dispatch), the driver does **not** close plant `qc` or the site inspection `insp`: the technician does (`ownedByMe` is `false`, `nextAction.waitingFor` = `qc_technician`, a tap answers `403 STAGE_NOT_YOURS`). The other stages stay the driver's. An order with **no technician**: the driver closes every stage as before, so a trip never waits for a technician nobody sent. Which stages wait is `DRIVER_APP_QC_DRIVER_WAITS_STAGES` (default `qc,insp`; `insp` only keeps plant QC with the driver). Dispatch can record any stage.
- A stage another login records has **no button**: `nextAction.kind` is `none`, `nextAction.label` says "Waiting for the QC technician" and `nextAction.waitingFor` is the role (`qc_technician`, `dco`, `dispatch`). Each stage also has `ownedByMe`. A tap on it answers `403 STAGE_NOT_YOURS`. Dispatch can record any stage.
- **A truck waits for its pump:** a truck cannot start pouring before the pump of its order is installed. The site inspection `insp` **can** end. If the pump install of the order is not complete yet, pouring does not start: the trip is in a state of its own, `currentStage.key` = `waiting_for_pump` (label "Waiting for the pump", `status` stays `in_progress`), with **no button**: `nextAction.kind` is `none`, `nextAction.label` is "Waiting for the pump to be installed", `nextAction.waitingFor` is `pump`, and a tap on `pouring` answers `409 WAITING_FOR_PUMP`. When the pump install ends (the pump operator's tap, GPS or Dispatch) pouring starts by itself, a minute after the install ended, and the trip is at `pouring` on the next refresh. An order with no pump job is not held; with several pumps one installed pump is enough, because a truck pours into whichever pump is ready.
- **The pump pours with the trucks:** the pump job's `pouring` stage starts with the first truck of the order that pours and ends with the last truck (the pump goes on to `cleaning`), so the pump operator does not have to tap it. If the operator taps it first, that stays.
- The operator of a pump is told of its jobs (push and notification list).

### QC technician

A separate login (not a driver, not a pump operator). He has no truck or pump (`nextStep` = `qc_home`); he works on the trips of his company, truck and pump jobs together. A truck trip and a pump job have their own ids, so the paths carry the kind (`truck` or `pump`).

0. **Assignment:** Dispatch (a role that may, set in `DRIVER_APP_QC_ASSIGN_ROLES`, default Manager, Head, Group Admin) picks the technician of each order in the order's Stages box (live order popup). The technician sees **only the orders assigned to him** and gets a `qc_assigned` notification (push too) when an order is given to him or taken off him (`data.assigned`). `DRIVER_APP_QC_ONLY_ASSIGNED=false` shows him every order of his company instead.
1. `GET qc/trips?filter=needs_me|today|upcoming|done` - the trips of today of his orders; the ones waiting for him first (`needsMe`).
2. `GET qc/trips/{type}/{id}` - order, truck number, **DN number** (`null`: the Optimizer has none until the ERP link), grade / mix code, quantity, site and customer (shown from the start), the stages and the `qc` block (`canAct`, `requiredReadings`).
3. `POST qc/trips/pump/{id}/start` - starts the plant QC of a pump job (a truck trip starts with loading, the driver's).
4. `POST qc/trips/{type}/{id}/stage` `{stage: "qc"|"insp", slumpMm?, temperatureC?, cubes?, remarks?, at?}` - finishes plant QC or the site inspection. At the site inspection of a **truck** trip `slumpMm` (0-300) and `temperatureC` (0-60) are **required**, `cubes` (whole number) and `remarks` are optional; a missing or wrong value answers `422 VALIDATION_ERROR` with `fields` and the trip stays as it was. The same tap again (a retry) answers `alreadyDone: true` and adds no second reading. The readings are shown on the stage (`stages[].readings`). Dispatch sees them on the stages of the order (order tracking), and the technician gets a `qc_needed` notification (and push) once for each trip of his orders that reaches plant QC or the site inspection.

## 5. All endpoints

**Used by the Optimizer (28):** `GET app/config` · `POST auth/send-otp` · `auth/resend-otp` · `auth/verify-otp` · `auth/refresh` · `auth/sign-out` · `GET me` · `POST me/photo` · `GET vehicles` · `POST vehicles/select` · `POST devices` · `devices/remove` · `GET home` · `GET trips` · `GET trips/history` · `GET trips/{id}` · `POST trips/{id}/accept` · `decline` · `start` · `stage` · `rejection` · `POST location` · `GET notifications` · `POST notifications/{id}/read` · `notifications/read-all` · `GET reasons` · `GET issues` · `POST issues`.

**Not used by the Optimizer (the path exists, the answer is empty or `409 NOT_AVAILABLE`):** `POST me/availability` · `GET/POST trips/{id}/payment` · `GET cash` · `POST trips/{id}/pod` · `GET trips/{id}/delivery-note` · `GET delivery-notes/{no}` · `GET/POST trips/{id}/handover` · `GET/POST messages` · `support/*` · `POST firebase/token` · `POST chat-files`.

**QC technician (4):** `GET qc/trips` · `GET qc/trips/{type}/{id}` · `POST qc/trips/{type}/{id}/start` · `POST qc/trips/{type}/{id}/stage`.

Details of every call: the Swagger console.

## 6. Notifications and push

- The list: `GET notifications` (`unread` badge in `home`). Categories: `trip_assigned` (a new trip), `trip_changed` (time, truck or driver changed), `trip_cancelled`, `pump_ready` (a truck that was waiting for the pump: the pump is installed and pouring has started; `tripType` `truck`, `tripId` is the truck trip; refresh `trips/{id}`). They are written every minute.
- **Push (FCM)** goes to the phones registered with `auth/verify-otp` (`device.token`) or `POST devices`. The push has a title and body and a **data** payload: `category`, `tripType` (`truck` | `pump`), `tripId`. On a push, refresh `home` / `trips/{id}`.
- A token that FCM reports as invalid is switched off on the server; send it again with `POST devices` when the app gets a new token.

## 7. Problems and rejected loads

`GET reasons` gives `issueTypes`, `issueReasons`, `rejectionReasons`, `declineReasons`.
`POST issues` (`breakdown` · `delay` + `delayMinutes` · `site_not_ready` · `accident` · `other` + `remarks`) and `POST trips/{id}/rejection` (`reasonId`, `quantity` ≤ the trip's m³, only after the truck reached the site: `travel`, `insp`, `pouring`, `cleaning`) tell Dispatch in the Optimizer.

## 8. Error codes

| Code | HTTP | Meaning |
|---|---|---|
| `UNAUTHORIZED` | 401 | no / wrong token: refresh, else sign in |
| `SESSION_EXPIRED` | 401 | the refresh token is not valid: phone screen |
| `NOT_A_DRIVER`, `ACCOUNT_INACTIVE` | 403 | not a driver / inactive: contact RMB admin |
| `DRIVER_NOT_FOUND` | 404 | the number is not a driver |
| `INVALID_OTP`, `OTP_EXPIRED`, `OTP_ATTEMPTS_EXCEEDED`, `INVALID_VERIFICATION_SESSION` | 422 | code problems (`attemptsRemaining` with `INVALID_OTP`) |
| `RESEND_TOO_SOON`, `TOO_MANY_REQUESTS` | 429 | wait (`resendAfterSeconds`) |
| `VALIDATION_ERROR` | 422 | `fields` |
| `VEHICLE_NOT_SELECTED` | 409 | select a truck / pump first (`nextStep: select_vehicle`) |
| `VEHICLE_NOT_ASSIGNED` | 403 | the vehicle is not the driver's |
| `VEHICLE_MISMATCH` | 409 | the trip is on another vehicle |
| `ANOTHER_TRIP_ACTIVE` | 409 | finish the running trip first (`activeTripId`) |
| `TRIP_NOT_FOUND` | 404 | not on the driver's list (maybe reassigned) |
| `TRIP_ALREADY_STARTED`, `TRIP_DECLINED`, `TRIP_NOT_STARTED` | 409 | wrong moment for accept / start / stage |
| `STAGE_MISMATCH` | 409 | not the current stage (`currentStage`): refresh the trip |
| `STAGE_NOT_YOURS` | 403 | the stage is recorded by another login (the QC technician); Dispatch can record it |
| `WAITING_FOR_PUMP` | 409 | the truck is at `waiting_for_pump`: pouring cannot start before the pump of its order is installed (`nextAction.waitingFor` is `pump`) |
| `WAITING_FOR_TRUCK` | 409 | the pump job is at pouring and a truck of its order has not finished pouring (not started, or still pouring): the pump pouring cannot be ended (`nextAction.waitingFor` is `truck`, `kind` is `none`); it ends with the last truck |
| `NOT_QC_TECHNICIAN` | 403 | the login is not a QC technician (the `qc/*` calls) |
| `REJECTION_NOT_ALLOWED` | 409 | the load has not reached the site |
| `NOT_AVAILABLE` | 409 / 404 | the part is not used by the Optimizer |

## 9. Testing

1. Ask us for a **test driver** (phone number) that has trips on today's live schedule and a truck. Without a trip the driver sees an empty home (`nextStep: no_vehicle` if no truck is mapped).
2. Sign in with the phone and code `123456`.
3. Walk through: `home` → `trips/{id}` → `start` → `stage` (each `nextAction.stage`) → `location` → `notifications`. The dispatcher sees every tap in the Live Schedule.
4. `curl` example:
```
curl -H 'Accept: application/json' -H 'Content-Type: application/json' -d '{"phone":"<phone>"}' https://rmb.testingenv.co.in/api/driver/v1/auth/send-otp
curl -H 'Accept: application/json' -H 'Content-Type: application/json' -d '{"verificationId":"<id>","otp":"123456"}' https://rmb.testingenv.co.in/api/driver/v1/auth/verify-otp
curl -H 'Accept: application/json' -H 'Authorization: Bearer <accessToken>' https://rmb.testingenv.co.in/api/driver/v1/home
```

## 10. Coming later (not in this version)

- Sign-in as a **truck** with a QR code on the truck (a scan screen in the app), for trucks that have one phone and two drivers a day.
- A real SMS provider for the code.
- A shift (morning / night) on the driver.

Keep one thing in mind: the Optimizer and the Cash app are **separate systems** (own server, database, users, tokens, Firebase project and app ID). A login of one never works in the other.

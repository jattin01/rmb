# RMB Optimizer: customer app API

For Udit (mobile app). It is the customer side of the RMB Optimizer. It has the **same paths and fields as the AntFast Cash customer app** for what the two have in common, so the Cash customer app can be copied and pointed at the Optimizer. This guide says what stays, what goes and what is new.

**Live console (try every call):** `https://rmb.testingenv.co.in/api-docs/customer`
**Base URL:** `https://rmb.testingenv.co.in/api/customer/v1`

## 1. What the Optimizer customer app does

A customer of RMB signs in with his mobile number and sees **his own orders**:

- the order, its site, mix, quantity, planned time and state (Scheduled, Delivering, Completed, Cancelled);
- the **stage of every truck** (loading, quality check, on the way, site inspection, pouring, cleaning, return) with times;
- the **forecast** (on time, or running late and when it should finish);
- the **truck on a map** while it is on its trip, and its **arrival time** at the site;
- the **quality check** recorded by the QC technician (slump, temperature, cubes, remarks);
- **notifications** and push.

It does **not** place orders (orders go through RMB's ERP), has no sign-up, no payment and no wallet. The driver's name and phone are never shown (only the truck's number).

## 2. What to change in the Cash customer app (checklist)

1. **Base URL** -> `https://rmb.testingenv.co.in/api/customer/v1`. A separate system: own server, users, tokens.
2. **App ID / bundle ID** `com.rmbreadymix.customer` (Android and iOS), different from the Cash customer app. **Firebase:** its own project and app ID (push only). The key is set on the server (`FIREBASE_CUSTOMER_CREDENTIALS`); nothing is sent until it is.
3. **Theme** (RMB Optimizer).
4. **Sign-in = mobile number + 6-digit code.** `POST auth/sign-in` -> `POST auth/sign-in/verify-otp`. No passcode, no sign-up, no guest, no KYC. A number that is not a customer of RMB answers `404 CUSTOMER_NOT_FOUND` ("This number is not registered with RMB").
5. **Hide the Cash screens listed below** (the Optimizer has no endpoint for them).
6. `access.canSubmitOrders`, `canCreateDraftOrders` and `canMakePayments` are `false`: use them to hide ordering.
7. **Words:** show `label`, `statusLabel` and the stage names from `GET app/config` as they are. They come from the server.

### Cash screens to hide

- **Account:** sign-up, passcode (forgot / reset), guest mode, KYC, documents, account deletion, company information.
- **Money:** payments, payment methods, wallet and top-up, invoices, receipts, price breakdown.
- **Order placing:** new order, projects, locations and service area, catalogue (mix codes, pump types and sizes, structure types, temperature, approved services), delivery time windows, site access files.
- **Reviews and chat:** rate the delivery (rating), order chat and Firebase chat, support tickets.
- **Cash order proposal steps:** "Confirmation needed", schedule proposal (approve, deny, new time), operations agreement, scheduled-delivery screen, delivery signatures (proof of delivery).

What stays is in the next section.

## 3. Screens and the calls behind them

| Screen | Call | What it gives |
|---|---|---|
| Launch | `GET app/config` (public) | versions, support phone, stage words, tabs, `canPlaceOrders: false` |
| Sign in | `POST auth/sign-in`, `POST auth/sign-in/verify-otp` (`POST auth/sign-in/resend-otp`) | `accessToken`, `refreshToken`, `user`, `access` |
| Keep signed in | `POST auth/refresh` | new tokens (the refresh token works once) |
| Home | `GET home` | `userName`, `companyName`, `activeOrders` (cards), `unreadNotifications` |
| My orders | `GET orders?status=today\|upcoming\|active\|completed\|cancelled\|all&query=&page=&pageSize=` | order cards |
| Order details | `GET orders/{orderId}` | the card, project, **forecast**, every **pump job** of the order first and then every truck trip, each with its **stages** (`type`: `pump` or `truck`; `done` / `current` / `pending` with times) |
| Live tracking | `GET orders/{orderId}/tracking` | per truck: stage, position, distance, **arrival time**; per pump: stage; the truck the screen follows at the top |
| Site operations | `GET orders/{orderId}/operations` | trucks, pumps, technician, progress on the site |
| Quality check | `GET orders/{orderId}/quality-check` | the QC technician's records |
| Notifications | `GET notifications`, `PATCH notifications/{id}`, `POST notifications/mark-all-read` | the list |
| Push | `POST devices`, `DELETE devices` | register / remove the phone |
| Profile | `GET me`, `POST auth/sign-out` | the customer |

## 4. How it works

- **Order states** (`status`): `scheduled` (not started), `delivering` (a truck is loaded and on its trip), `completed` (every truck has poured), `cancelled`. `statusLabel` is the text to show.
- **Stages of a truck trip:** `loading`, `qc`, `travel`, `insp`, `pouring`, `cleaning`, `return`. A pump job: `qc`, `travel`, `insp`, `install`, `pouring`, `cleaning`, `return`. Each stage has a `label` for the customer, e.g. "On the way to your site". A truck that has finished the site inspection while the pump of the order is not installed yet is **waiting for the pump**: its stage `code` is `waiting_pump` (label "Waiting for the pump") until the pump install ends, then pouring starts and the code is `pouring`. The pump pours with the trucks: its `pouring` starts with the first truck and ends with the last.
- **Tracking screen:** poll it every `tracking.intervalSeconds` (15 s) while a truck is on its way. The truck is on the map only while `truckVisible` is `true` (during its trip); otherwise show `truckHiddenNote`.
- **Arrival time:** `estimatedArrival` is the time the truck is at the site. Once it is there it is the real time (`isEstimated: false`); before, it is the plan moved by the delay (`isEstimated: true`).
- **Forecast:** `status` is `not_started`, `on_time` or `delayed`; `delayMinutes`, `originalFinish`, `forecastFinish` and a ready `message`.
- **Quality check:** `pending` until the QC technician records something; each record is a checkpoint (plant quality check or site inspection of a trip) with a `note` like "Slump 95 mm · 28.5 °C · 6 cubes taken".
- **Notifications** (`category`): `order_scheduled`, `time_changed`, `truck_on_the_way`, `truck_arrived`, `pouring_started`, `delayed` (told again each time the delay grows by 15 minutes), `delivered`. A push has `orderId` and `category`: open that order.
- **Own orders only.** An order of another customer answers `404 ORDER_NOT_FOUND`.
- **One phone at a time:** a new sign-in stops the older tokens of the customer.
- **Times:** `YYYY-MM-DDTHH:mm:ss` in the schedule timezone (Asia/Dubai).

## 5. Errors

`{ "code": "...", "message": "..." }`; a validation error also has `fields`. Show `message`, branch on `code`.

| `code` | HTTP | Meaning |
|---|---|---|
| `VALIDATION_ERROR` | 422 | a field is missing or wrong (`fields`) |
| `CUSTOMER_NOT_FOUND` | 404 | the number is not a customer of RMB |
| `ACCOUNT_INACTIVE` | 403 | the customer is switched off |
| `TOO_MANY_REQUESTS`, `RESEND_TOO_SOON` | 429 | too many codes / wait (`resendAfterSeconds`) |
| `INVALID_OTP` | 422 | wrong code (`attemptsRemaining`) |
| `OTP_EXPIRED`, `OTP_ATTEMPTS_EXCEEDED`, `INVALID_VERIFICATION_SESSION` | 422 | ask for a new code |
| `UNAUTHORIZED` | 401 | no token, or not a customer token: sign in |
| `SESSION_EXPIRED` | 401 | refresh failed: sign in again |
| `ORDER_NOT_FOUND` | 404 | not an order of this customer |
| `NOT_FOUND` | 404 | notification not found |

## 6. Testing

1. Ask us for a **test customer** (mobile number) that has an order of today on the live schedule.
2. Sign in with the number and the code `123456` (testing / local only; there is no SMS provider yet).
3. Walk through: `home` -> `orders` -> `orders/{id}` -> `tracking`. The stages and the truck move as the driver taps the stages in the driver app.
4. `curl`:
```
curl -H 'Accept: application/json' -H 'Content-Type: application/json' -d '{"phone":"<number>"}' https://rmb.testingenv.co.in/api/customer/v1/auth/sign-in
curl -H 'Accept: application/json' -H 'Content-Type: application/json' -d '{"verificationId":"<id>","otp":"123456"}' https://rmb.testingenv.co.in/api/customer/v1/auth/sign-in/verify-otp
curl -H 'Accept: application/json' -H 'Authorization: Bearer <accessToken>' https://rmb.testingenv.co.in/api/customer/v1/orders
```

## 7. Later (not in this version)

- **Placing an order** from the app: it goes through RMB's ERP. It needs the ERP link and a decision on the screens. The customer's projects, sites and mixes would come with it.
- A real SMS provider for the code.
- Several people of one customer signing in (team members). Now: one mobile number per customer.

Keep one thing in mind: the Optimizer customer app and the Cash customer app are **separate systems** (own server, database, tokens, Firebase project and app ID). A login of one never works in the other.

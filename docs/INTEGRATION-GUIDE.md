# Craveh — Integration Guide

**Group 6 · IT 3206N Integrative Programming**

One section per assigned area. Read your own section closely; skim the others
so nobody is blindsided by a question that lands sideways.

Every section has the same shape:

- **What it does** — in one paragraph
- **Which requirement it covers** — from the project brief
- **How it works** — the flow, step by step
- **The files** — where to look
- **Why it's built this way** — the decisions, and the reasons
- **Course topics it demonstrates** — what to name when asked
- **Likely questions** — with answers

---

## Who owns what

| Area | Owner | Brief requirement |
|---|---|---|
| Google OAuth sign-in | **Hannah** | External API #1 · token-based authentication |
| Email (SMTP) + RabbitMQ | **Zsof** | External API #2 · message broker for async tasks |
| OpenStreetMap + Leaflet | **Martin** | External API #3 · geolocation |
| Internal APIs | **Lance** | Custom RESTful API · SQL database · CI |
| Payment gateway | shared — built by Zsof | Payment flow, webhooks, idempotency |

The payment gateway isn't in the split, but it's the most interesting part of
the system and the likeliest thing to be asked about. Its section is at the
end; everyone should read it.

---

# 1. Google OAuth sign-in — Hannah

## What it does

A customer can sign in with their Google account instead of creating a Craveh
password. Google proves who they are; Craveh never sees their Google password.
If they already had a Craveh account under the same email, the two are
**linked** rather than duplicated.

## Which requirement it covers

> *Seamlessly integrate at least two external APIs*
> *API endpoints must be protected using token-based authentication*

Google Identity Services is one of the external APIs, and this is where the
token story starts.

## How it works

1. The account page loads Google's script and asks our own
   `api/auth_config.php` for the Client ID. The ID is public — it ships inside
   the page — so this endpoint needs no authentication and holds no secret.
2. The customer clicks the Google button and signs in **on Google's domain**.
   Craveh is not involved and never sees the password.
3. Google hands the browser an **ID token**: a signed JWT containing the user's
   `sub` (a permanent id), email, name and picture.
4. The browser POSTs that token to `api/google_login.php`. It does not decide
   who the user is — it just forwards the claim.
5. The server verifies the token by calling Google's `tokeninfo` endpoint, then
   checks three things:
   - **Issuer** — did Google actually issue this?
   - **Audience (`aud`)** — was it issued for *our* Client ID?
   - **`email_verified`** — has Google confirmed the address?
6. Identity resolution: look up `google_id` first, then email.
   - Found by `google_id` → returning user
   - Found by email with no `google_id` → **same person, link the accounts**
   - Neither → new customer, `password_hash` left NULL
7. The server issues **its own JWT**, and from then on every API call carries
   `Authorization: Bearer <our token>`. Google's token is used once and
   discarded.

## The files

| File | Role |
|---|---|
| `api/google_login.php` | Verification and identity resolution |
| `api/auth_config.php` | Publishes the Client ID |
| `assets/js/account.js` | Renders the button, forwards the credential |
| `api/jwt.php` | Issues and verifies our own tokens |
| `database/migrations/001_integrations.sql` | Added `google_id`, `auth_provider`, made `password_hash` nullable |

## Why it's built this way

**Why check `aud`?** This is the check most implementations skip, and it's the
one that matters. A Google ID token is valid wherever it goes — it just says
"Google vouches for this person for application X." If we didn't compare `aud`
against our own Client ID, anybody with their own Google app could mint a
token and sign in as any of our users. The token being *real* is not the same
as the token being *for us*.

**Why match on `sub` before email?** A Google account's email address can
change. `sub` is the only identifier Google promises never will. Matching on
email alone would also mean a customer who already had a password account gets
a second row instead of being linked — the duplicate-identity failure.

**Why does `password_hash` allow NULL?** A Google-only account has no local
password. Inventing one would be worse than leaving it empty. `login.php`
checks for this and returns a helpful message — *"This account signs in with
Google"* — instead of a misleading "invalid password."

## Course topics it demonstrates

- **Application / API level integration** — the contract, not the database, is the integration point
- **Authentication** — OAuth 2.0 tokens, from the course's list of API auth mechanisms
- **Identity across systems** — *"is this the same customer as in the ERP? Match on what — email, tax ID, fuzzy name?"* This is exactly that problem, and the answer is: match on the identifier the provider guarantees is stable
- **Duplicate records created by two systems inserting the same person** — prevented by the linking logic
- **Synchronous request/response** — the verification call blocks; the user waits

## Likely questions

**"Does Craveh see the user's Google password?"**
No. The sign-in happens on Google's domain. We receive a signed token and
nothing else.

**"What stops someone forging that token?"**
It's signed by Google. We verify the signature through Google's tokeninfo
endpoint, and we check that it was issued for our Client ID specifically.

**"What if the same person signs up twice, once with a password and once with Google?"**
They end up in one row. We match on Google's `sub` first and email second; an
existing account gets its `google_id` filled in rather than a second row being
created. You can demonstrate it: sign up with a password, log out, sign in
with Google using the same address, and the user id is unchanged.

---

# 2. Email (SMTP) + RabbitMQ — Zsof

These two are one story: the broker decides *when* the work happens, SMTP does
the work.

## What it does

When an order is placed, the customer gets a confirmation email and the
kitchen gets a "new order" alert — but neither is sent during checkout. The
order publishes an event to a message queue and returns immediately. A
separate program picks the event up and sends the emails.

## Which requirement it covers

> *Use a message broker for async tasks*
> *Seamlessly integrate at least two external APIs*

RabbitMQ (hosted by CloudAMQP) is the broker. Gmail's SMTP server is an
external API.

## How it works

**At checkout** (`api/save_order.php`):

1. Open a database transaction
2. Insert the order header into `orders`
3. Insert each line into `order_items`
4. Insert an `order.created` event into the **`outbox`** table
5. Commit — all four succeed or none do
6. *After* the commit, publish the event to RabbitMQ and stamp
   `outbox.published_at`
7. Return to the customer. The page is done.

**In the worker** (`worker/order_worker.php`), running in its own terminal:

1. Retry any `outbox` rows still unpublished
2. Fetch waiting messages from the queue
3. For each `order.created`:
   - Build the customer's confirmation, insert a `notifications` row, send it
   - Look up everyone with `role = 'admin'`, build the kitchen alert, send it to each
4. Sleep five seconds, repeat

**Sending** (`api/mailer.php`) is the SMTP conversation itself:

```
connect to smtp.gmail.com:587
  ← 220  server ready
  → EHLO craveh.local
  ← 250  hello
  → STARTTLS                  upgrade the plain socket to TLS
  ← 220  go ahead
  [TLS negotiated — everything after this is encrypted]
  → EHLO craveh.local          greet again; the earlier one is discarded
  → AUTH LOGIN
  ← 334  send the username
  → <username, base64>
  ← 334  send the password
  → <app password, base64>
  ← 235  accepted
  → MAIL FROM:<...>  RCPT TO:<...>  DATA
  ← 354  go ahead
  → headers, blank line, body, then a lone "."
  ← 250  queued
  → QUIT
```

## The files

| File | Role |
|---|---|
| `api/broker.php` | RabbitMQ client over the HTTP management API; publish, consume, outbox retry |
| `api/mailer.php` | The SMTP client above |
| `worker/order_worker.php` | The consumer loop and the two handlers |
| `api/save_order.php` | Writes the outbox row inside the order transaction |
| `database/migrations/003_messaging.sql` | `outbox` and `notifications` tables |
| `database/migrations/005_staff_notifications.sql` | Let one order notify several people |

## Why it's built this way

**Why a broker for an email at all?** Because sending mail is slow and can
fail, and neither should be the customer's problem. SMTP to Gmail takes a
second or two on a good day and can hang on a bad one. Putting it on a queue
means checkout returns immediately and the email happens on its own time.
This is the course's **synchronous vs asynchronous** distinction made concrete.

**Why the outbox?** This is the part worth understanding properly. Saving the
order (MySQL) and publishing the event (RabbitMQ) are operations against two
different systems, and there is a moment between them. If the broker is
unreachable in that moment, the order exists and the event does not — and
nothing records the discrepancy. Writing the event into an `outbox` table
*inside the order's own transaction* makes "an order was placed" and "an
`order.created` event exists" a single atomic fact. Publishing happens after
the commit; if it fails, the row stays unpublished and the worker retries it.
A broker outage becomes a **delay instead of a loss**.

You can demonstrate this: stop the worker, place an order, and
`SELECT * FROM outbox` shows the row waiting with `published_at` NULL.

**Why is the worker idempotent?** A broker's HTTP API acknowledges a message
as it hands it over, and a worker can be restarted mid-batch. So "notify about
this order" has to be safe to run twice. The `notifications` table has a unique
key on `(order_id, recipient, channel)` — a second attempt hits the key instead
of sending a second email.

**Why did migration 005 change that key?** It was originally
`(order_id, channel)`, which was correct while an order meant exactly one
email. The moment the kitchen also gets notified, that key would email the
customer and then reject every staff member as a duplicate. Adding the
recipient keeps the property that matters — nobody is emailed twice about the
same order — while letting one order reach several people.

**Why HTTP instead of AMQP?** Speaking AMQP from PHP needs either a native
extension or a Composer dependency, neither of which fits a plain XAMPP
install. RabbitMQ exposes the same operations over HTTPS, so we use that.
**Be honest about the cost**: the HTTP API acknowledges on delivery, so the
processing step is at-most-once, where a long-lived AMQP consumer would hold
the message until the work succeeded. The outbox on the way in and the unique
key on the way out are what compensate.

**Why write every email to a log file too?** When SMTP works, the log is a
record of what was sent. When it fails, it's the delivery. Either way there's
evidence.

## Course topics it demonstrates

- **Middleware architecture** — a broker between systems, exactly as the notes describe: *"an intermediary software layer designed to route messages, queue operations and translate data"*
- **Synchronous vs asynchronous** — checkout is sync, notification is async
- **Idempotency** — *"sending the same request twice has the same effect as sending it once"*
- **Business process level integration** — one business event (an order) fanning out across systems, with rules about failure
- **What moves / how / when** — the payload is an `order.created` event, the transport is AMQP over HTTPS, the trigger is event-driven publish
- **Loose coupling** — `save_order.php` doesn't know a worker exists; the worker doesn't know a checkout page exists. They share only the event's shape
- **Partial failure** — *"8,000 of 10,000 rows loaded, and no record of which"* is the failure the outbox exists to prevent

## Likely questions

**"Why not just send the email directly in `save_order.php`?"**
Because the customer would wait for it, and a slow or failing mail server would
make checkout slow or fail. The order succeeding and the email being sent are
different concerns with different failure modes.

**"What happens if RabbitMQ is down when someone orders?"**
The order still succeeds. The event is already committed to the `outbox` table
inside the same transaction, and the worker publishes it when the broker comes
back. Nothing is lost — it's a delay.

**"What if the worker crashes halfway through a batch?"**
Anything already notified stays notified; anything not yet notified is still in
the queue or the outbox. The unique key on `notifications` means a message
processed twice can't produce two emails.

**"Is that a real message broker?"**
Yes — RabbitMQ, hosted by CloudAMQP, with a durable queue. You can open the
RabbitMQ Manager and watch messages arrive and drain.

---

# 3. OpenStreetMap + Leaflet — Martin

## What it does

At checkout, the customer pins their exact delivery location — by searching an
address, clicking the map, dragging the marker, or using their device's
location. On the order history page, an active order shows a map with the
restaurant, the real road route, and a courier marker that advances as the
order progresses.

## Which requirement it covers

> *Seamlessly integrate at least two external APIs (e.g. Stripe, Google Maps)*

The brief names Google Maps as an example. We use the OpenStreetMap stack
instead, which is three separate services.

## How it works

**Three external services, three jobs:**

| Service | Job | Called when |
|---|---|---|
| **Nominatim** | Geocoding — address text to coordinates | The customer searches an address |
| **OSRM** | Routing — a road path between two points | A tracker map opens |
| **OSM tiles** | The map imagery itself | Any map renders |

**Pinning at checkout:**

1. The customer types an address and presses Search
2. `geocodeAddress()` calls Nominatim, restricted to the Philippines
3. Up to five matches come back; the customer picks one
4. A draggable marker is placed; clicking or dragging adjusts it
5. The coordinates travel with the order and are stored in
   `orders.delivery_lat` / `delivery_lng`

**Tracking:**

1. The history page calls `api/track_order.php` for each active order
2. That returns the store, the destination, the courier's position as a
   fraction `0…1`, and an ETA
3. The page fetches the road route from OSRM **once** and draws it
4. `pointAlongRoute()` places the courier at that fraction along the real
   route, measured by distance rather than by number of points
5. It polls every ten seconds; if the status changed, the card re-renders

## The files

| File | Role |
|---|---|
| `assets/js/map.js` | Geocoding, routing, interpolation, marker helpers |
| `assets/js/checkout.js` | The pin: search, click, drag, geolocation |
| `assets/js/history.js` | The tracker: map setup and polling |
| `api/track_order.php` | Returns store, destination, courier position, ETA |
| `database/migrations/001_integrations.sql` | `delivery_lat`, `delivery_lng` |
| `database/migrations/002_tracking_and_admin.sql` | `dispatched_at`, `delivered_at` |

## Why it's built this way

**Why OpenStreetMap instead of Google Maps?** Google Maps requires a billing
card on the API key. OSM needs no key and no account, so there is no quota to
exhaust and no card to expire. For a graded demonstration, "nothing can fail
for billing reasons" was worth more than nicer tiles.

**Why does geocoding only run on a button press?** Nominatim's usage policy
asks for no more than one request per second and explicitly no
search-as-you-type. Firing a request per keystroke would breach it. Respecting
a provider's rate limits is part of integrating with them.

**Why is the courier's position derived rather than measured?** Be straight
about this: **there is no GPS device.** We know when the order was dispatched
(`dispatched_at`, stamped by the admin status change) and roughly how long a
delivery takes, so the position is interpolated along the route.

What makes that defensible is where the calculation sits. `track_order.php`
returns a *position*; the map consumes a *position*. If a courier app started
posting real GPS tomorrow, only the middle of that one file would change, and
the map would not know the difference. That is the course's point about putting
a **contract** in front of a data source.

**Why interpolate by distance and not by point index?** A road route has dense
points at corners and sparse points on straight stretches. Stepping through
them evenly would make the marker crawl around bends and leap down highways.
Measuring cumulative distance makes it move at a constant speed.

**Why does routing fall back to a straight line?** If OSRM is unreachable the
map still draws, just less prettily. A demonstration should degrade, not break.

## Course topics it demonstrates

- **Application / API level integration** — three separate third-party contracts
- **Presentation / UI level integration** — *"unify only at the glass"*: the map shows data from the storefront, the admin panel and two external services as one picture
- **Contract in front of a data source** — the tracking response is the contract; the interpolation is an implementation detail behind it
- **Failure modes** — timeouts and unreachable providers handled with a fallback
- **Rate limits** — honouring a provider's usage policy
- **GPS / geolocation**, which the documentation template explicitly asks about

## Likely questions

**"Is the courier marker real GPS?"**
No. The route is real — fetched from OSRM. The position along it is derived
from the dispatch timestamp and an expected duration. It sits behind the same
response shape a real GPS feed would produce, so swapping one in wouldn't
change the map.

**"Why not Google Maps?"**
It needs a billing card on the key. OpenStreetMap needs no account at all,
which removes a whole class of demo-day failure.

**"What happens if the geocoder can't find the address?"**
The customer is told, and can still click or drag the pin manually. The order
also goes through without a pin — it just can't be tracked on a map.

---

# 4. Internal APIs — Lance

## What it does

Everything the browser talks to. One custom RESTful API over MySQL, protected
by tokens, covering authentication, the menu, the cart, orders, tracking,
payments and administration.

## Which requirement it covers

> *Implement at least one custom RESTful API. Data must be read from/written to a database*
> *API endpoints must be protected using token-based authentication*
> *Basic CI pipeline integration is expected*

**Present this as one API with groups, not nineteen separate APIs.**

## How it works

**The groups:**

| Group | Endpoints |
|---|---|
| Auth | `login` `signup` `google_login` `logout` `session` `auth_config` |
| Menu & cart | `menu_items` `cart` |
| Orders | `save_order` `history` `track_order` |
| Payments | `create_payment` `payment_webhook` `mock_pay` |
| Admin | `admin.php?action=…` (8 actions) |

**Every request passes through the same gate** (`api/bootstrap.php`):

1. Set JSON and security headers
2. Read `Authorization: Bearer <token>`
3. Verify the token's signature, issuer and expiry (`api/jwt.php`)
4. `requireLogin()` → 401 if no valid token
5. `requireAdmin()` → 403 if the role isn't `admin`

**Placing an order** is the most interesting path:

1. `requireLogin()` establishes who is ordering
2. Validate the address, phone and payment method
3. Merge duplicate cart lines by item id
4. **Look up every price from `menu_items`** — the browser's prices are ignored
5. Sum the total in centavos
6. Open a transaction: insert `orders`, insert `order_items`, insert the outbox event
7. Commit, clear the cart, respond

## The files

| File | Role |
|---|---|
| `api/bootstrap.php` | Shared setup: headers, DB, token verification, role checks |
| `api/jwt.php` | HS256 encode and verify, written out by hand |
| `api/.htaccess` | Forwards the `Authorization` header to PHP |
| `api/save_order.php`, `history.php`, `cart.php`, `menu_items.php` | The core endpoints |
| `api/admin.php` | All administrative actions |
| `database/craveh_db_structure.sql` + `migrations/` | 13 tables |
| `.github/workflows/ci.yml` | The CI pipeline |

## Why it's built this way

**Why hand-write the JWT?** About ninety lines, and every check in it can be
explained. Two of those checks matter:

- **The `alg` check.** A JWT's header *requests* an algorithm. Trusting it is
  the classic JWT vulnerability: a token presented with `{"alg":"none"}` would
  be accepted with no signature at all. We compare the header against the one
  algorithm we accept, first, before anything else.
- **`hash_equals` for the signature.** A normal `===` returns as soon as it
  finds a differing byte, and how long it took leaks how much of a forged
  signature was correct — enough to guess one byte at a time.

**Why is the role read from the database and not the token?** A token stays
valid until it expires. A role baked into one would keep a revoked
administrator working for up to two hours. One extra query per request makes
revocation immediate.

**Why does `.htaccess` exist?** Apache strips the `Authorization` header under
CGI and FastCGI. Without those rules every token is invisible to PHP and every
request silently looks like a guest. It is the kind of bug that costs an
afternoon.

**Why prepared statements everywhere?** Every value is bound, never
concatenated, so no user input reaches SQL as syntax. Even the admin filters —
which look like they'd need string building — assemble the clause but still
bind each value.

**Why does the server ignore the browser's prices?** Because a client can edit
them. The cart sends item ids and quantities; the server looks up the current
name and price. Totals are summed in centavos so repeated float addition can't
drift.

**Why separate `status` and `payment_status`?** `status` is where the *food*
is; `payment_status` is where the *money* is. A GCash order is paid before
it's cooked; a cash order is delivered before it's paid. One column couldn't
express both without lying about one.

**What the CI pipeline does:** on every push it lints every PHP and JavaScript
file, **fails the build if `api/config.php` is ever committed**, and loads the
schema plus all five migrations into a real MySQL container to prove they
apply cleanly.

## Course topics it demonstrates

- **Application / API level integration** — REST over HTTP with JSON, *"the default for new work"*
- **Contract** — one published interface: endpoints, fields, errors, status codes
- **Coupling** — the consumer depends on the contract, not the database schema
- **Authentication** — token-based, from the course's list
- **Data level integration** — one owner per fact; prices live in `menu_items` and nowhere else
- **Single source of truth** — *"exactly one system owns each field"*
- **Business process level** — the order transaction spanning several tables atomically
- **Compliance and audit** — `order_status_history` gives every status change a traceable, logged path

## Likely questions

**"How many APIs do you have?"**
One, with six groups of endpoints.

**"How are the endpoints protected?"**
A bearer token on every request. You can show it: in the browser console
`api('history.php')` returns your orders, while a raw `fetch` of the same
endpoint returns 401 — same endpoint, one has the header.

**"What stops SQL injection?"**
Prepared statements throughout; no value is ever concatenated into a query.

**"What stops a customer paying less than the order is worth?"**
The server never reads prices from the browser. It looks up every price from
`menu_items` at the moment the order is placed.

---

# 5. Payment gateway — built by Zsof, everyone should read

## What it does

A customer can pay with GCash. They leave Craveh for a checkout page, authorise
the payment, and come back. The order is marked paid — but **not** because they
came back.

## How it works

1. `create_payment.php` asks the configured gateway to open a checkout and
   returns its URL
2. The browser is redirected away from Craveh
3. The customer authorises
4. The gateway sends a **signed server-to-server webhook** to
   `api/payment_webhook.php`
5. That handler verifies the signature, records the event, and marks the order
   paid
6. The customer's browser returns to the history page, where the order is
   already paid

## Why it's built this way

**Why doesn't the redirect back mark it paid?** Because the browser coming
back only proves the browser came back. Anyone can type the return URL. The
signed callback is the only thing that can be trusted, and it is the only code
in the project that writes `payment_status = 'paid'`.

**Why is the webhook idempotent?** Providers retry until they get a 2xx, so
the same event arrives more than once. `webhook_events` has a unique key on
`(provider, event_id)`, and the event is recorded and applied **in one
transaction**:

- a duplicate fails on the key, so the order isn't touched twice
- if applying it fails, the rollback removes the event row too, so the next
  retry is processed rather than swallowed as a duplicate

Recording the event in a separate transaction would break that second property
— and that's the half most implementations get wrong.

**Why is the provider behind an interface?** `PaymentGateway` declares three
operations: open a checkout, verify a webhook, normalise an event. Two
implementations satisfy it — a built-in simulator and Xendit Test Mode. The
order pipeline never learns which is in use.

**This wasn't a theoretical precaution.** We started with PayMongo; it closed
new registrations partway through the project. The interface is what absorbed
that, and switching providers is one line in `config.php`.

## The honest part

**The gateway we demo is our own simulator, not a live provider.** Say so
plainly, and then say what *is* real: the redirect out, the signed callback,
the signature verification, the idempotency, and the whole order state
machine. Only the bank is ours.

Frame it as the design decision it was. "We were forced to make the provider
swappable, and here are two implementations behind one interface" is a better
answer than "we used PayMongo and it worked" — because it's the course's own
lesson about **loose coupling** demonstrated under pressure rather than
described.

## Course topics it demonstrates

- **Idempotency** — the textbook case
- **Webhooks** — *"the provider calls you when something happens"*
- **Loose coupling** — a provider replaceable by configuration
- **Contract** — three methods every gateway must satisfy
- **Synchronous and asynchronous together** — exactly the course's GCash example: you wait for the payment to clear, then the app takes care of the rest
- **Failure modes** — timeouts, 502 on an unreachable gateway, retries
- **Compensating actions** — a failed payment leaves the order intact and retryable

---

# Course topics — reverse map

If asked "which integration concepts does your system demonstrate," this is the
answer, with where to point.

| Course topic | Where it appears |
|---|---|
| Point-to-point architecture | The browser → API calls |
| **Middleware architecture** | RabbitMQ between the API and the worker |
| Service-oriented ideas | The `PaymentGateway` interface; replaceable implementations |
| **Data level** integration | One owner per fact; prices only in `menu_items` |
| **Application / API level** | REST + JSON contracts, four external providers, webhooks |
| **Business process level** | Order → payment → kitchen → delivery, with rules for failure |
| **Presentation / UI level** | The tracker map unifying storefront, admin and two external services |
| What moves / how / when | `order.created` payload · AMQP over HTTPS · event-driven trigger |
| **Coupling** | Consumers depend on contracts, not schemas |
| **Contract** | The API's endpoints, fields and error shape |
| **Payload** | The event body; the webhook body |
| **Idempotency** | Webhook unique key; notification unique key |
| **Synchronous vs asynchronous** | Checkout is sync; notification is async |
| Latency vs throughput | Why email left the request path |
| Single source of truth | Prices, roles, order status each owned once |
| Identity across systems | Google `sub` vs email; account linking |
| Duplicate records | Prevented by that linking |
| Compliance and audit | `order_status_history` records who changed what, and which system did it |
| Partial failure | The outbox pattern |
| Schema drift | Migrations applied in order, verified by CI |

---

# Questions anyone might get

**"Who did what?"**
Hannah — Google OAuth. Zsof — email and the message broker. Martin —
OpenStreetMap and the delivery map. Lance — the internal API, database and CI.
The payment gateway was built by Zsof.

**"Why is this more complicated than it needs to be?"**
Most of the complexity is the brief's. A food ordering site doesn't need a
message broker or token authentication; the requirements name both explicitly.
What we added beyond the minimum — the outbox and the idempotency guards — is
about sixty lines, and it's the difference between having a broker and being
able to answer what happens when it's down.

**"What would you do differently?"**
Settle the payment provider earlier. We lost time to PayMongo closing
registrations, and while the interface that resulted is a better design, it
wasn't planned.

**"What's not finished?"**
Nothing required. The Xendit implementation is written but untested against
the live API; email sends from a personal Gmail rather than a business domain;
and the system runs locally rather than deployed.

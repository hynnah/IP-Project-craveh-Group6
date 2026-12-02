# Craveh — Team Briefing

**Group 6 · IT 3206N Integrative Programming**
Last updated: 2 December 2026

Read this before touching the repo. It covers what exists, what's real versus
simulated, how to get it running, and what's still open. Roughly ten minutes.

For full setup detail see `README.md`. This document is the shorter version
plus the parts a reader of the README wouldn't know.

---

## 1. Where we are

Every technical requirement in the brief is implemented and working.

| Requirement | Status |
|---|---|
| Custom RESTful API | ✅ 26 endpoints under `api/` |
| SQL database | ✅ MySQL, 13 tables |
| Message broker (async) | ✅ RabbitMQ via CloudAMQP, with a PHP worker |
| 2+ external APIs | ✅ Google Identity, OpenStreetMap, Gmail SMTP |
| Token-based auth | ✅ HS256 JWT, `Authorization: Bearer` |
| CI pipeline | ✅ GitHub Actions, passing |
| Architecture diagram | ✅ `docs/craveh-architecture.png` |
| API docs | ✅ `docs/Craveh.postman_collection.json` |
| NoSQL database | ➖ Not required — confirmed, MySQL alone is fine |

Branch: work merges to `main` through pull requests. `main` is green on CI.

---

## 2. What's in the repository

```
├── menu.html, checkout.html, history.html, account.html   customer pages
├── mock-gcash.html                 simulated gateway checkout
├── admin/                          staff dashboard + order management
├── assets/js/
│   ├── common.js                   API helper, token storage, cart, session
│   ├── map.js                      Leaflet, geocoding, routing
│   └── menu.js checkout.js history.js account.js
├── api/                            the whole API (see below)
├── worker/order_worker.php         the broker consumer (runs in a terminal)
├── database/
│   ├── craveh_db_structure.sql     base schema + 24 menu items
│   └── migrations/001…005          run in order
├── docs/                           diagram + Postman collection
└── .github/workflows/ci.yml        lint + schema load on every push
```

### The API, grouped by job

We present this as **one API with groups**, not nineteen separate APIs.

| Group | Files | What it does |
|---|---|---|
| **Security** | `bootstrap.php`, `jwt.php`, `.htaccess` | Verifies the bearer token on every request; reads the caller's role from the database |
| **Auth** | `login.php` `signup.php` `google_login.php` `logout.php` `session.php` `auth_config.php` | Issues tokens; verifies Google ID tokens |
| **Menu & cart** | `menu_items.php` `cart.php` | Browsing and the cart |
| **Orders** | `save_order.php` `history.php` `track_order.php` | Places orders, lists them, tracks delivery |
| **Payments** | `create_payment.php` `payment_webhook.php` `mock_pay.php`, `payments/` | Gateway checkout and the signed callback |
| **Admin** | `admin.php` | One endpoint, selected by `?action=` |
| **Messaging** | `broker.php` `mailer.php` | RabbitMQ and SMTP clients |

---

## 3. The integrations — and what's real

This is the table to agree on **before** the defense, because someone will
ask.

| Integration | Real or simulated | Detail |
|---|---|---|
| **Google Identity** | 🟢 Real | Live OAuth. Browser gets a signed ID token, our server verifies issuer, audience and `email_verified` before trusting it |
| **OpenStreetMap** | 🟢 Real | Nominatim geocodes every address search; OSRM returns the actual road route. Live HTTP calls |
| **Gmail SMTP** | 🟢 Real | Emails genuinely arrive. We speak SMTP directly over TLS — no library |
| **CloudAMQP / RabbitMQ** | 🟢 Real | Managed broker in Singapore. Durable queue, real publish and consume |
| **Payment gateway** | 🟡 Simulated | The *flow* is real — redirect out, signed webhook back, idempotent handler. The provider is ours. PayMongo closed signups mid-project, so we built it behind an interface; a Xendit implementation sits beside the simulator |
| **Courier position** | 🟡 Derived | The route is real. Where the marker sits along it is interpolated from the dispatch time, not from a GPS device |

**How to talk about the two amber ones.** Don't apologise for them. The
payment provider being swappable is the course's own "loose coupling" lesson,
and we were forced into demonstrating it. The courier position sits behind a
response contract a real GPS feed would satisfy without the map changing —
which is the point of putting a contract in front of a data source.

### Three things worth understanding

**The outbox.** Placing an order writes to MySQL *and* records the
`order.created` event in an `outbox` table — in the same transaction. Only
then does it publish to RabbitMQ. Without that, a broker outage would mean the
order exists and the event doesn't, and nobody would know. You can demo this:
stop the worker, place an order, `SELECT * FROM outbox` shows the row waiting.

**Idempotency.** Payment providers retry until they get a 2xx, so the same
event arrives more than once. `webhook_events` has a unique key on
`(provider, event_id)`, and the event is recorded and applied in one
transaction — a duplicate fails on the key, and a failure rolls back both so
the next retry still works.

**One event, two emails.** The worker turns a single `order.created` into a
confirmation for the customer and an alert for the kitchen. That fan-out is
the clearest argument for having a broker at all.

---

## 4. Getting it running

Full detail in `README.md`. The short version:

1. **Clone into `C:\xampp\htdocs\`** — PHP has to be executed by Apache
2. Start **Apache and MySQL** in XAMPP
3. phpMyAdmin → Import `database/craveh_db_structure.sql`
4. Import **every migration in order**: `001` → `002` → `003` → `004` → `005`
5. Copy `api/config.example.php` → `api/config.php` (defaults match a fresh XAMPP)
6. Open `http://localhost/IP-Project-craveh-Group6/menu.html`

Optional, each independent — anything you skip degrades gracefully:

- **Google sign-in** — needs a Client ID in `config.php`; without it the button just doesn't render
- **Broker** — needs a free CloudAMQP instance; without it events queue in `outbox` and nothing breaks
- **Email** — needs a Gmail App Password; without it the worker writes to `worker/notifications.log`
- **Admin** — `UPDATE users SET role = 'admin' WHERE email = '...';`

### Four things that will waste your afternoon

1. **Don't use VS Code Live Server.** Port 5500 serves static files only. It does not execute PHP, so every API call fails silently and the site looks broken for no visible reason. Use `localhost`.
2. **Log out and back in** after pulling. Authentication moved from sessions to tokens; an old session isn't a login any more, and you'll look like a guest.
3. **Run migrations in order.** Each builds on the last.
4. **Use plus-addressing for test accounts** — `yourname+test@gmail.com` reaches your inbox but is a distinct account to Craveh. Don't invent addresses like `test@gmail.com`; a real stranger owns that and will receive the order confirmation.

---

## 5. Running the demo

Have two things open beside the browser: **a terminal with the worker**, and
**your email inbox**.

```powershell
C:\xampp\php\php.exe worker\order_worker.php
```

Then:

1. Sign in with Google (shows OAuth)
2. Add items, go to checkout
3. Search an address and drag the pin (shows live geocoding)
4. Pay with GCash → the blue gateway page → Authorise
5. History: *Paid via GCash*, tracker on **Confirmed**
6. **Watch the worker terminal** print, then the email arrive
7. Admin panel → set the order to Preparing, then Out for Delivery
8. Back to History: the courier marker moves along the route

Set `'delivery_minutes' => 2` in `$store_config` so the marker visibly moves.

Two extras worth showing if asked:

- **Token protection** — in the browser console, `api('history.php')` returns your orders; raw `fetch('api/history.php')` returns 401. Same endpoint, one has the header.
- **Idempotency** — re-send the same webhook in Postman; it returns `{"duplicate": true}` and the order is untouched.

**Test on the network you'll present from.** Some campus wifi blocks outbound
port 587, which would kill the email step.

---

## 6. What's still open

### NoSQL — settled

The brief's *"both SQL or NoSQL"* reads two ways. It has been confirmed that
MySQL alone is acceptable, so there is nothing to build here.

If it comes up in the Q&A: we evaluated adding MongoDB for the webhook event
payloads and notification documents — both already JSON and append-only — and
judged it unnecessary once the requirement was clarified.

**Nothing open now requires new code.** What remains is documentation and
rehearsal.

### Unclaimed tasks

| Task | Effort | Notes |
|---|---|---|
| Fill the Roles and Responsibilities table in the Word document | 15 min | Currently placeholders |
| Decide what goes in "Live Deployment Link" | 5 min | We aren't deployed. Either blank or "runs locally via XAMPP" — don't submit `[Insert Link]` |
| Re-export the architecture figure into the Word document | 10 min | It changed when SMTP was added; the current figure says "three external services" |
| Reword the external-API count in the docs | 10 min | Our table counts CloudAMQP as an external API. Better to present it as middleware and name Google, OSM and Gmail as the three |
| Rehearse the demo end to end | 30 min | On the presentation network |

### Known limitations, stated deliberately

Say these plainly if asked — they're better owned than discovered:

- The broker is reached over RabbitMQ's **HTTP management API**, not AMQP. Avoids adding Composer to XAMPP; the cost is at-most-once delivery for the processing step, compensated by the outbox and the unique keys
- **Tokens can't be revoked** before they expire. That's the trade stateless auth makes; lifetime is two hours
- **Xendit is written but untested** against the live API. The simulator is the default
- **Email sends from a personal Gmail**, which caps around 500/day and isn't the restaurant's domain
- `client_orders` and `analytics` are **retained but unused** — the first superseded by `orders` + `order_items`, the second is page-view telemetry and the wrong shape for order events

---

## 7. If you only remember four things

1. Use **`localhost`**, never Live Server
2. Run **all five migrations** in order
3. **Log out and back in** after pulling
4. The payment gateway is a **simulator** and we present that as a design decision, not a shortfall

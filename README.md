# Craveh — Integrative Programming Final Project

**Group 6 · IT 3206N — Integrative Programming**

Craveh is a food ordering web application. It began as a storefront over a
database; this build adds the parts that make it a system that *integrates* —
federated sign-in, token-protected APIs, an external payment gateway, live
delivery tracking on a map, and a message broker that moves work off the
request path.

![Architecture](docs/craveh-architecture.png)

---

## 1. What this project demonstrates

| Requirement | How it is met |
|---|---|
| Custom RESTful API | 26 documented JSON endpoints under `api/` |
| Data read from / written to a database | MySQL, 13 tables, prepared statements throughout |
| Message broker for async tasks | RabbitMQ (CloudAMQP); a PHP worker sends order confirmations off-request |
| Two or more external APIs | Google Identity, OpenStreetMap (Nominatim + OSRM), CloudAMQP, Gmail SMTP |
| Token-based authentication | HS256 JWTs, `Authorization: Bearer`, no server-side session identity |
| CI pipeline | GitHub Actions: PHP and JS linting, plus a real MySQL schema load |

The system sits at three of the four integration levels from the course
material: **data** (one owner per fact), **application / API** (contracts
between the browser, this server, and external providers), and **business
process** (an order that spans the kitchen and a payment provider, with rules
about what happens when a step fails).

---

## 2. Architecture

```
  Admin browser          Customer browser
        │                       │   │  └──────► Google Identity  (OAuth 2.0 ID token)
        │                       │   └─────────► OpenStreetMap    (geocode · route · tiles)
        └───────────┬───────────┘
                    │  JSON over HTTP · Authorization: Bearer <JWT>
         ┌──────────▼───────────────────────────┐
         │   PHP API  (XAMPP · Apache · PHP 8)  │◄──── signed webhook ──── Payment gateway
         │   auth · menu · cart · orders ·      │────► open checkout ────►
         │   tracking · payments · admin        │
         └───┬───────────────────────┬──────────┘
             │ prepared statements   │ publish order.created
             │ transactions          │
    ┌────────▼────────┐     ┌────────▼─────────┐
    │  MySQL          │     │  RabbitMQ        │  (CloudAMQP)
    │  craveh_group6  │     │  craveh.orders   │
    └────────▲────────┘     └────────┬─────────┘
             │                       │ consume
             │   ┌───────────────────▼─────────┐
             └───┤  Notification worker (CLI)  │──► Gmail SMTP
                 └─────────────────────────────┘    (customer + kitchen)
```

A full-resolution diagram is in [`docs/craveh-architecture.svg`](docs/craveh-architecture.svg).

### Technology stack

| Layer | Technology | Why |
|---|---|---|
| Frontend | HTML, CSS, vanilla JavaScript | No build step; the integration logic stays readable |
| Mapping | Leaflet + OpenStreetMap | No API key and no billing account, so no quota can fail mid-demo |
| Backend | PHP 8 | Runs on XAMPP, matching the course environment |
| Database | MySQL / MariaDB | Relational integrity across orders, items and payments |
| Authentication | Google Identity Services + HS256 JWT | Federated sign-in; stateless API auth |
| Payments | `PaymentGateway` interface — built-in simulator or Xendit Test Mode | Loose coupling: the order pipeline never learns the provider |
| Messaging | RabbitMQ via CloudAMQP | Asynchronous work with a durable queue |
| Email | Gmail SMTP over TLS | Order confirmations and kitchen alerts, sent by the worker |
| Geolocation | Nominatim (geocoding), OSRM (routing) | Address → coordinates → road route |
| Server | XAMPP (Apache + MySQL) | Local development |

---

## 3. Setup

### Requirements
XAMPP with Apache, MySQL and PHP 8+.

### Steps

1. **Clone into the web root.** PHP has to be executed by Apache, so the
   project must live under `htdocs`:
   ```
   cd C:\xampp\htdocs
   git clone https://github.com/hynnah/IP-Project-craveh-Group6.git
   ```

2. **Start Apache and MySQL** from the XAMPP Control Panel.

3. **Create the database** — phpMyAdmin → **Import** →
   `database/craveh_db_structure.sql`.

4. **Run every migration in order**, from `database/migrations/`:

   | Migration | Adds |
   |---|---|
   | `001_integrations.sql` | payment + OAuth columns, `payments`, `webhook_events` |
   | `002_tracking_and_admin.sql` | dispatch timestamps, `order_status_history` |
   | `003_messaging.sql` | `outbox`, `notifications` |
   | `004_fix_menu_images.sql` | repairs three menu image paths |
   | `005_staff_notifications.sql` | lets one order notify the customer *and* staff |

5. **Create your config** — copy `api/config.example.php` to `api/config.php`.
   The `local` defaults match a fresh XAMPP install, so usually nothing needs
   editing.

6. **Open** `http://localhost/IP-Project-craveh-Group6/menu.html`.

> **Use `localhost`, not VS Code Live Server.** Live Server (port 5500) serves
> static files only — it does not execute PHP, so every API call fails
> silently and the site looks broken for no visible reason.

### Verify

```sql
SHOW TABLES;                                -- 13 after all migrations
SELECT COUNT(*) FROM menu_items;            -- 24
SHOW COLUMNS FROM orders LIKE 'payment%';   -- 4
```

### Optional: Google sign-in

1. Google Cloud Console → new project → **Google Auth Platform**
2. **Audience** — *Internal* (organisation accounts only) or *External* (add
   each tester under Test users)
3. **Clients** → Create client → **Web application**
   - Authorized JavaScript origins: `http://localhost` and `http://localhost:80`
   - Authorized redirect URIs: leave empty; the JavaScript API does not use them
4. Add to `api/config.php`:
   ```php
   $google_config = ['client_id' => 'YOUR_ID.apps.googleusercontent.com'];
   ```

Without this the Google button simply does not render.

### Optional: the message broker

Without it, nothing breaks — events accumulate in the `outbox` table and are
published once a broker is configured.

1. Create a free **Little Lemur** instance at [cloudamqp.com](https://www.cloudamqp.com)
2. From the instance's AMQP details (`amqp://USER:PASS@HOST/VHOST` — on this
   plan the user and vhost are the same string), add to `api/config.php`:
   ```php
   $broker_config = [
       'enabled'  => true,
       'api_url'  => 'https://YOUR_HOST.rmq.cloudamqp.com/api',
       'user'     => 'YOUR_USER',
       'password' => 'YOUR_PASSWORD',
       'vhost'    => 'YOUR_VHOST',
       'queue'    => 'craveh.orders',
   ];
   ```
3. Run the worker in its own terminal and leave it open:
   ```
   C:\xampp\php\php.exe worker\order_worker.php
   ```

### Optional: email notifications

Without this the worker writes confirmations to `worker/notifications.log`
instead, and nothing breaks.

Gmail needs an App Password, not your account password: turn on 2-Step
Verification, then create one at
[myaccount.google.com/apppasswords](https://myaccount.google.com/apppasswords).

```php
$smtp_config = [
    'enabled'    => true,
    'host'       => 'smtp.gmail.com',
    'port'       => 587,
    'username'   => 'you@gmail.com',
    'password'   => 'your16charapppassword',
    'from_email' => 'you@gmail.com',
    'from_name'  => 'Craveh',
];
```

`extension=openssl` must be enabled in `php.ini` for the TLS upgrade. Check
with `php -m | findstr openssl`.

### Optional: the admin panel

```sql
UPDATE users SET role = 'admin' WHERE email = 'you@example.com';
```
Then open `admin/admin-dashboard.html`. There is no separate admin login — the
same token is used, with the role checked server-side on every request.

---

## 4. API

Full documentation is the Postman collection at
[`docs/Craveh.postman_collection.json`](docs/Craveh.postman_collection.json).
Import it, run **Auth → Login**, and its test script captures the token so
every other request is authenticated automatically.

### Authentication

| Method | Endpoint | Description | Auth |
|---|---|---|---|
| POST | `/api/login.php` | Email and password for a JWT | No |
| POST | `/api/signup.php` | Create an account, returns a token | No |
| POST | `/api/google_login.php` | Verify a Google ID token, create or link the account | No |
| GET | `/api/session.php` | Current user and cart | Optional |
| GET | `/api/auth_config.php` | Public front-end settings | No |
| POST | `/api/logout.php` | Save the cart; client discards its token | Yes |

### Menu and cart

| Method | Endpoint | Description | Auth |
|---|---|---|---|
| GET | `/api/menu_items.php` | Available menu items | No |
| POST | `/api/cart.php` | Get, save or clear the cart | Optional |

### Orders

| Method | Endpoint | Description | Auth |
|---|---|---|---|
| POST | `/api/save_order.php` | Place an order; writes `orders` + `order_items` + `outbox` in one transaction | Yes |
| GET | `/api/history.php` | The caller's own orders with line items | Yes |
| GET | `/api/track_order.php` | Store, destination, courier position, ETA | Yes |

### Payments

| Method | Endpoint | Description | Auth |
|---|---|---|---|
| POST | `/api/create_payment.php` | Start or resume a gateway checkout | Yes |
| POST | `/api/payment_webhook.php` | Gateway callback — the only endpoint that marks an order paid | Signature |
| GET/POST | `/api/mock_pay.php` | Simulator only: the provider's side of the conversation | Reference |

### Admin — `/api/admin.php?action=…`

| Action | Description |
|---|---|
| `get_stats` | Revenue, active orders, orders awaiting payment |
| `get_orders` | All orders, filterable by status and search |
| `get_order` | One order with items and full status history |
| `update_order_status` | Advance an order; drives the customer's tracker |
| `get_menu_items` / `save_menu_item` / `delete_menu_item` | Menu management |
| `upload_image` | Menu item photo upload |

Every endpoint returns JSON. Failures use `{"success": false, "error": "..."}`
with a matching HTTP status: 400 malformed, 401 no usable token, 403
insufficient permission, 404 not found or not yours, 409 conflicts with
current state, 502 upstream provider unreachable.

---

## 5. Design decisions worth defending

**`status` and `payment_status` are separate columns.** `status` is where the
*food* is; `payment_status` is where the *money* is. A GCash order is paid
before it is cooked; a cash-on-delivery order is delivered before it is paid.
One column could not express both.

**Only the webhook marks an order paid.** A customer's browser returning from
the gateway proves only that the browser returned — anyone can type the return
URL. The signed server-to-server callback is the source of truth.

**The webhook is idempotent.** A provider retries until it receives a 2xx, so
the same event arrives more than once. `webhook_events` has a UNIQUE key on
`(provider, event_id)`, and the event is recorded and applied in a single
transaction — so a duplicate is rejected by the key, and a failure rolls back
*both*, leaving the next retry free to succeed.

**Order events go through a transactional outbox.** Saving an order and
publishing its event are two different systems with a moment in between. If
the broker is down in that moment, the order exists and the event does not,
and nobody finds out. Writing the event inside the same transaction makes
them one atomic fact; the broker being unavailable becomes a delay rather than
a loss.

**Signatures are compared with `hash_equals`.** A byte-by-byte comparison
returns as soon as it finds a difference, and how long it took leaks how much
of a forged signature was correct.

**The JWT header's `alg` is checked against the one algorithm we accept.**
Trusting the header is the classic JWT vulnerability — a token claiming
`{"alg":"none"}` would otherwise be accepted with no signature at all.

**Roles are read from the database, not from the token.** A token is valid
until it expires, so a role baked into one would keep a revoked administrator
working for up to two hours.

**Google sign-in matches on `sub` before email.** A Google account's email can
change; `sub` is the only identifier Google promises is stable. Matching on
email alone would also give an existing local account a second row instead of
linking it.

**Prices come from the database, never the browser.** The cart sends item ids
and quantities; the server looks up the current name and price. Totals are
summed in centavos so repeated float addition cannot drift.

**PHP's timezone is pinned to Asia/Manila.** MySQL returns `TIMESTAMP` columns
in its session timezone while PHP defaults to UTC, so delivery timestamps were
being read eight hours out and the courier marker never moved. It is the
textbook timezone mismatch, and it was live in this project until it was found.

---

## 6. Project structure

```
IP-Project-craveh-Group6/
├── menu.html, checkout.html, history.html, account.html
├── mock-gcash.html                 # simulated gateway checkout page
├── style.css
├── admin/
│   ├── admin-dashboard.html, admin-orders.html
│   ├── admin-common.js, admin-app.css
├── assets/
│   ├── images/menu/                # menu photos committed with the repo
│   └── js/
│       ├── common.js               # API helper, token, cart, session
│       ├── map.js                  # Leaflet, geocoding, routing
│       └── menu.js, checkout.js, history.js, account.js, mock-gcash.js
├── api/
│   ├── bootstrap.php               # shared setup, auth guards, store config
│   ├── jwt.php                     # HS256 encode / verify
│   ├── broker.php                  # RabbitMQ over the HTTP management API
│   ├── mailer.php                  # SMTP client, written out rather than vendored
│   ├── .htaccess                   # forwards the Authorization header
│   ├── config.example.php          # copy to config.php (gitignored)
│   ├── session.php, signup.php, login.php, logout.php
│   ├── google_login.php, auth_config.php
│   ├── menu_items.php, cart.php
│   ├── save_order.php, history.php, track_order.php
│   ├── create_payment.php, payment_webhook.php, mock_pay.php
│   ├── admin.php
│   └── payments/
│       ├── gateway.php             # the PaymentGateway contract + factory
│       ├── mock_gateway.php, xendit_gateway.php
├── worker/
│   └── order_worker.php            # CLI consumer for the broker
├── database/
│   ├── craveh_db_structure.sql
│   ├── migrations/001…004
│   └── README.md
├── docs/
│   ├── craveh-architecture.svg / .png
│   └── Craveh.postman_collection.json
└── .github/workflows/ci.yml
```

---

## 7. Known limitations

These are deliberate, and each has a reason.

- **The broker is reached over RabbitMQ's HTTP management API rather than
  AMQP.** That avoids adding Composer to a XAMPP install, at the cost of
  at-most-once delivery for the processing step — the API acknowledges a
  message as it hands it over, where a long-lived AMQP consumer would hold it
  until the work succeeded. Compensated by the outbox on the way in and the
  unique key on `notifications` on the way out.
- **Email is sent from a personal Gmail account.** It works, but a business
  would use a transactional mail service with its own sending domain: free
  Gmail caps at roughly 500 messages a day. Every message is also appended to
  `worker/notifications.log`, so a failed send still leaves a record.
- **Tokens cannot be revoked before they expire.** That is the trade stateless
  authentication makes; the lifetime is kept to two hours.
- **The Xendit gateway is written but untested** against the live API. The
  built-in simulator is the default.
- **`client_orders` is retained but unused.** Orders moved to `orders` +
  `order_items`; the old table was left rather than dropped mid-project.
- **`analytics` is unused.** It is page-view telemetry and the wrong shape for
  the order events this system produces.

# Mr. Twin Backend

REST API backend for **Mr. Twin** — a portfolio marketplace project that mirrors real Accurate Online inventory (from a real IT/CCTV reseller) into a local database, then serves a storefront (catalog, customer auth, checkout) entirely on top of that local mirror. Accurate itself is **only ever read**, never written to — every customer transaction is a local order, never a real Accurate Sales Order. See [`PLANNING.md`](../PLANNING.md) for the full project rationale and architecture.

This repo (`mr-twin-backend`) is the single source of truth: it owns the Accurate OAuth connection, the sync jobs, and all REST endpoints consumed by `mr-twin-web`, `mr-twin-backoffice`, and (later) `mr-twin-mobile`.

## Tech stack

- Laravel 12 (PHP 8.2+)
- PostgreSQL
- Laravel Sanctum (customer + admin token auth)
- Laravel Scheduler + Queue (sync jobs)

## Requirements

- PHP 8.2+ with `pdo_pgsql`/`pgsql` extensions
- Composer
- PostgreSQL running locally (or reachable)
- Real Accurate Online OAuth credentials (client ID/secret) with access to at least one Accurate database — this project talks to a **real** Accurate account, not a sandbox

## Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
```

Edit `.env`:
- `DB_*` — point at your Postgres instance (a database matching `DB_DATABASE` must already exist, e.g. `createdb mr_twin_backend`)
- `ACCURATE_CLIENT_ID` / `ACCURATE_CLIENT_SECRET` — from your Accurate developer app
- `ACCURATE_REDIRECT_URI` — must exactly match the OAuth callback URL registered in Accurate's developer dashboard (protocol, host, and port all have to match — e.g. `http://localhost:8000/accurate/callback` if you run `php artisan serve` on the default port)
- `ACCURATE_SCOPES` — space-separated. At minimum `item_view item_category_view` (the project's two sync jobs need both; `item_category_view` is a separate scope from `item_view` even though it's still item-related — this isn't obvious from Accurate's public docs, only from the scope list in your own Accurate developer app dashboard)
- `OPENAI_API_KEY` — only needed for the AI curation features — the product draft (`POST /api/admin/products/{item}/ai-draft`) and image suggestions (`POST /api/admin/products/{item}/image-suggestions`); everything else works without it. `OPENAI_MODEL` defaults to a model with web search + Structured Outputs support — check platform.openai.com/docs for the current recommended model if the default stops working.
- `MIDTRANS_SERVER_KEY` / `MIDTRANS_CLIENT_KEY` — from a **sandbox** Midtrans account (dashboard.sandbox.midtrans.com → Settings → Access Keys); checkout still works without these (the order is created either way), it just won't have a `snap_token` to actually pay with. `MIDTRANS_IS_PRODUCTION` stays `false` for sandbox. `mr-twin-web` needs the matching `PUBLIC_MIDTRANS_CLIENT_KEY` in its own `.env` (see that repo's README) — the client key is meant to be public, only the server key is secret.
- `ORDER_PAYMENT_EXPIRY_MINUTES` — how long a freshly checked-out order stays payable, in minutes (default `60`). Once past `local_orders.expires_at`, `POST /api/orders/{order}/pay` returns 422 and marks the order `expired` — enforced app-side, independent of Midtrans's own webhook.

Then:

```bash
php artisan migrate
php artisan storage:link
```

`storage:link` exposes `storage/app/public` at `/storage` — without it, uploaded/imported product and banner images are saved but return 403/404 when the admin or storefront tries to load them.

## Running tests

The test suite runs against a real Postgres database, not SQLite — this project is Postgres-only (real Accurate data, `ilike`/`pg_trgm` search are Postgres-specific syntax that SQLite can't run), so testing against the same engine as production is the correct setup rather than a workaround. One-time setup:

```bash
createdb mr_twin_backend_testing
```

Then `php artisan test` — it reuses your `.env` Postgres host/user/password (only `DB_CONNECTION`/`DB_DATABASE` are overridden by `phpunit.xml`), runs full `RefreshDatabase` migrations against `mr_twin_backend_testing` per run, and never touches your real `mr_twin_backend` database.

## Admin account

There's no public admin registration — create the first one via tinker:

```bash
php artisan tinker --execute="App\Models\User::create(['name'=>'Admin','email'=>'admin@mrtwin.test','password'=>'password12345']);"
```

`POST /api/admin/login` with that email/password returns a Sanctum token. Every `/api/admin/*` route (except `login`) requires it — a `customer` token is rejected with 403 by the same polymorphic-guard reasoning as the customer-only routes (see Architecture notes).

## Connecting to Accurate

The OAuth authorize step is an interactive browser login — it can't be automated or run from an API client, so it's split across an unauthenticated browser step and authenticated API steps:

1. Start the server: `php artisan serve`
2. Open `http://localhost:8000/accurate/connect` **in a real browser** (not curl/Bruno) — log in and approve. Accurate redirects back to `/accurate/callback`, which exchanges the code for a token and shows a JSON confirmation. Unauthenticated by design — see Architecture notes.
3. `GET /api/admin/accurate/databases` (admin token required) — lists the Accurate databases (companies) available to your account.
4. `POST /api/admin/accurate/databases/select` (admin token) with `id_db` (and optionally `db_alias`) — picks the database and opens an API session against it.
5. `GET /api/admin/accurate/status` (admin token) — confirms `connected: true` and shows token/session health.

These are documented as requests in the [Bruno collection](#api-documentation-bruno) (steps 3–5 need the admin token set first; step 1–2 has to be opened in a browser).

Token refresh is on-demand and locked (not a blind `everyMinute()` cron) — see `app/Services/Accurate/AccurateClient.php` and PLANNING.md section 8 for why.

## Syncing data from Accurate

Once connected, pull categories and items into the local mirror tables — either from the CLI:

```bash
php artisan accurate:sync-categories --sync   # ~150 rows, fast
php artisan accurate:sync-items --sync        # can be tens of thousands of rows — slow
```

or on demand via `POST /api/admin/sync/categories` / `POST /api/admin/sync/items` (admin token) — these always dispatch to the queue (never run inline in the request) since a full item sync can take minutes, so `php artisan queue:work` needs to actually be running for the trigger to do anything. `GET /api/admin/sync/logs` and `GET /api/admin/sync/status` read the `sync_logs` table (`running`/`success`/`failed`, row count, error message) that every sync run — CLI or API-triggered — writes to.

Drop `--sync` on the CLI form to dispatch to the queue the same way; add `--dry-run` to fetch and print just the first page without writing anything — useful for sanity-checking field names against Accurate's real response shape before trusting a full sync.

Both jobs are also scheduled every 30 minutes (`routes/console.php`) once `php artisan schedule:work` (or a real cron calling `schedule:run`) is running.

**Customers** (needs the `customer_view` scope): `php artisan accurate:sync-customers --sync`, `POST /api/admin/sync/customers`, or nightly at 01:00 WITA. About 208k rows, ~15 minutes, copied into `synced_customers` (name, normalised phone/email, price category, suspended). Suspended records and records without a usable phone or email are not kept. These are not login accounts; nothing is written to Accurate. `tier_conflict` marks active records that share a phone or email but not a price category.

**Branch pricing.** Accurate prices each tier per branch. `synced_item_prices` holds the default branch's price and `synced_item_branch_prices` only the differences. A warehouse takes its prices from the Accurate branch chosen in the backoffice (Cabang → Edit); without one it sells at the default branch's price. Catalog and checkout both use `ProductDisplay::priceFor()`.

**Account activation.** `POST /api/auth/activation/code` (`identifier`: mobile number or email) then `POST /api/auth/activation` (`identifier`, `code`, `password`, `password_confirmation`). Codes go only to contacts of active Accurate customers (or already activated accounts); the answer is the same either way. WhatsApp via Fonnte (`FONNTE_TOKEN`); email only for customers without a phone. Without a token on a local machine the message is written to `storage/logs`. The tier is the single non-default tier among records sharing the proven contact, and is refreshed after each customer sync unless an admin chose one.

Synced data lands in `synced_items` / `synced_categories` — raw mirrors, untouched by curation. Nothing is customer-visible until an admin publishes it via `product_display`, through `GET/PUT /api/admin/products/{item}` and `POST/DELETE /api/admin/products/{item}/images` (admin token) — a proper curation UI is `mr-twin-backoffice`'s job, not built in this repo.

`POST /api/admin/products/{item}/ai-draft` (admin token) can draft `display_name`/`description`/`display_category`/`brand` for a single item by asking OpenAI to research it (web search + Structured Outputs, `App\Services\Ai\OpenAiClient`) — it only returns the draft, it never writes to `product_display` itself, so it's safe to call speculatively and just discard the result.

## Order status rules and stock reservation

Every status change goes through `App\Services\Orders\OrderWorkflow`, which also writes `local_order_status_histories`.

| From | Allowed next |
|---|---|
| `pending` | `processing` (paid only), `cancelled` |
| `processing` | `shipped` (paid only), `cancelled` |
| `shipped` | `completed` |
| `cancelled` | `processing` (only if a payment arrived after it was closed) |

An admin cancellation needs a `note`. A customer can cancel their own unpaid `pending` order (`POST /api/orders/{order}/cancel`).

Accurate is never written to, so storefront orders are held locally: **sellable = Accurate stock − quantities of orders holding stock**. An order stops holding stock when it is cancelled, when it is unpaid and past its deadline, or when an admin marks it as entered into Accurate (`PUT /api/admin/orders/{order}/accurate-recorded`, body `{"recorded": true}`).

`php artisan orders:expire` cancels overdue unpaid orders. It is scheduled every minute, so `php artisan schedule:work` (or cron) must be running.

## Branches

A branch is an Accurate warehouse (Accurate's own "branch" also covers marketplace channels). `php artisan accurate:sync-branches [--sync]`, `POST /api/admin/branches/sync` or the hourly schedule copy warehouses into `branches` and refresh `branch_stocks` for the active ones. Accurate is only read.

New branches start inactive; an admin activates them and fills address and location (`PUT /api/admin/branches/{branch}`). `branch_stocks` holds the physical quantity on hand, not reduced by orders. One branch takes about a minute (a few hundred requests). Queued runs are chained, one branch at a time, so emails on the same queue are not held up; a failed branch is logged in `sync_logs`, keeps its old stock and does not stop the rest. When more than one queue worker runs, raise `DB_QUEUE_RETRY_AFTER` above 900.

**Selling by branch.** `GET /api/catalog/branches` lists active branches that have a stock copy; catalog endpoints accept `branch_id`. Once such a branch exists, checkout requires `branch_id`. Sellable at a branch is the smaller of (Accurate's total − all held units) and (units in the branch − units held for that branch). The catalog uses the hourly copy; checkout reads the branch's warehouse live.

Mark an order as entered into Accurate only after its sales invoice or delivery order: a sales order alone does not move warehouse stock. The catalog may overstate a branch until its next sync; checkout still refuses.

Shipping rates are per zone and do not depend on the branch.

## Shipping

Admins manage flat rates per zone (`/api/admin/shipping-zones`); the storefront lists the active ones (`GET /api/catalog/shipping-zones`). Checkout requires `shipping_zone_id` once any zone is active, and copies the name and rate onto the order. With no zones, shipping is free.

Moving an order to `shipped` requires `courier`; `tracking_number` is optional (own delivery has none). Send `shipped` again to correct either. The customer closes the order with `POST /api/orders/{order}/complete`.

## Store pickup

Checkout with `fulfillment_method: "pickup"` needs a `branch_id` and no address or shipping zone; shipping is free. For such an order the status `shipped` means "ready at the branch" and needs no courier.

The buyer sees a 6-digit `pickup_code` once paid. An admin can only complete a ready order by sending that code (`{"status": "completed", "pickup_code": "123456"}`); admin responses never include it, and the buyer cannot complete the order themselves. A ready order that is never collected can be cancelled.

## Backoffice accounts

A user without `branch_id` is a central admin with full access (all accounts that existed before this). One with a branch is branch staff: only `orders` and `returns` of that branch, plus `me` and `logout`; other branches answer 404 and everything else 403. New admin routes go inside the `central` group in `routes/api.php`.

Central admins manage accounts at `/api/admin/users` and cannot delete themselves or give themselves a branch.

## Returns

A buyer can file a return for a `completed` order within 7 days of `completed_at` (`POST /api/orders/{order}/returns`, multipart): reason `damaged`, `wrong_item` or `not_as_described`, quantities per order item, and 1–3 photos of at most 2 MB. Photos are stored on the private `local` disk and served through 30-minute signed links.

Admin flow: `requested` → `approved` or `rejected` (needs a note) → `received`, where each line is marked sellable or not. The refund (item prices only, not shipping) is sent outside this system and just flagged.

Sellable returned units stop being reserved while the order is not yet entered into Accurate. Once it is, the team records the sales return in Accurate, which is what raises the stock.

## Customer account

`/api/me` (profile and company data), `/api/me/password`, and `/api/me/addresses` (up to 10, exactly one default). Orders copy `company_name` and `tax_id` at checkout. Price tiers are still assigned by an admin only.

`POST /api/auth/forgot-password` and `/reset-password` send a 60-minute link to `FRONTEND_URL/reset-password`. The email is queued, so `php artisan queue:work` must be running.

## Login limits

Both logins allow 5 attempts a minute per email and IP address (reset by a successful login) and 20 a minute per IP address, answering 429 with `Retry-After`. Behind a reverse proxy or CDN, configure trusted proxies, or every visitor shares the proxy's address.

## Order status emails

`PATCH /api/admin/orders/{order}` follows the rules above. Any time an order's status actually changes — whether from this endpoint or from the Midtrans webhook below — `App\Observers\LocalOrderObserver` queues an email (`App\Mail\OrderStatusUpdatedMail`) via the same `database` queue the sync jobs use (a no-op update with the same status doesn't re-trigger it). `php artisan queue:work` needs to be running for it to actually go out, same requirement as syncing. Locally `MAIL_MAILER=log` (the default) writes the rendered email to `storage/logs/laravel.log` instead of a real inbox — no SMTP setup needed to see it working. `FRONTEND_URL` (default `http://localhost:5173`, `mr-twin-web`'s dev port) is used to build the "Lihat Detail Pesanan" link in the email.

## Payments (Midtrans)

Checkout (`POST /api/orders`) creates the order (`payment_status: unpaid`) first, then asks Midtrans for a Snap payment token — the order exists either way, even if the Midtrans call fails (`snap_token` just comes back `null`, and the customer can retry via `POST /api/orders/{order}/pay`). The frontend never trusts its own popup callback for "did it work" — only `POST /api/webhooks/midtrans` (signature-verified with `hash_equals()`, idempotent via the `webhook_events` table) is allowed to flip `payment_status`/mark the order `processing`.

Every checkout/retry sends Midtrans a **freshly generated `order_id`** (`{order_number}-{random}`, stored as `local_orders.midtrans_order_id`) rather than reusing `order_number` directly — Midtrans permanently ties `order_id` to one transaction lifecycle and rejects re-creating a transaction for one it's already seen (`"order_id has already been taken"`), even once that prior attempt expired. The webhook looks the order up by `midtrans_order_id` (the most recent attempt), not `order_number`.

Two things you need for this to work locally, beyond the sandbox keys mentioned above:
- **Midtrans needs to reach your webhook** — `http://localhost:8000` isn't reachable from Midtrans's servers, so point your sandbox dashboard's payment notification URL at a tunnel (e.g. `ngrok http 8000`, then set the notification URL to `https://<your-ngrok-subdomain>.ngrok-free.app/api/webhooks/midtrans` in dashboard.sandbox.midtrans.com → Settings → Configuration).
- `php artisan queue:work` running — the same order-status-email path above fires once the webhook marks an order paid.

Without a working webhook you can still see everything except the final `paid` state: the order gets created, the Snap popup opens with real sandbox test cards, but `payment_status` will stay `unpaid` until the webhook actually lands.

## API documentation (Bruno)

The [`bruno/`](./bruno) folder is a full [Bruno](https://www.usebruno.com) collection covering every endpoint in this API — open it directly in the Bruno app (`Open Collection` → select the `bruno` folder). It's plain text and lives in git, so it stays in sync with the code instead of drifting like a wiki page would.

- Select the **Local** environment (base URL `http://localhost:8000`).
- Folders are numbered in the order you'd actually use them: **Accurate Connection** → **Catalog** → **Customer Auth** → **Orders** → **Admin**.
- Running **Customer Auth › Register** or **Login** auto-saves the returned token into the `customer_token` environment variable via a post-response script — every request under **Orders** already reads `{{customer_token}}`, so there's no manual copy-pasting. **Admin › Login** does the same into `admin_token`, which the rest of the **Admin** folder reads.
- Every request has a `docs` block explaining what it does and any non-obvious behavior (why a 404 instead of 403, why `product_id` isn't an Accurate item ID, etc).

### Endpoint summary

| Method | Path | Auth | Notes |
|---|---|---|---|
| GET | `/accurate/connect` | none | browser-only, starts OAuth |
| GET | `/accurate/callback` | none | OAuth redirect target |
| GET | `/api/catalog/products` | none | filter: `display_category`, `brand`, `min_price`, `max_price`, `q` (typo-tolerant via `pg_trgm`) |
| GET | `/api/catalog/products/{id}` | none | 404 if unpublished |
| GET | `/api/catalog/products/{id}/related` | none | other published products, same `display_category`, max 8 |
| GET | `/api/catalog/categories` | none | distinct `display_category` in use |
| POST | `/api/auth/register` | none | returns Sanctum token |
| POST | `/api/auth/login` | none | returns Sanctum token |
| POST | `/api/auth/logout` | customer token | revokes current token |
| GET | `/api/orders` | customer token | own orders only |
| GET | `/api/orders/{id}` | customer token | 404 if not the owner |
| POST | `/api/orders` | customer token | checkout — live Accurate stock check, server-side pricing, issues a Midtrans Snap token |
| POST | `/api/orders/{id}/pay` | customer token | (re)issue a Snap token when `payment_status` isn't `paid` yet |
| POST | `/api/webhooks/midtrans` | none — signature-verified | Midtrans payment notifications, idempotent |
| POST | `/api/admin/login` | none | returns Sanctum token |
| POST | `/api/admin/logout` | admin token | revokes current token |
| GET | `/api/admin/accurate/databases` | admin token | list Accurate databases |
| POST | `/api/admin/accurate/databases/select` | admin token | pick database + open session |
| GET | `/api/admin/accurate/status` | admin token | connection health |
| POST | `/api/admin/sync/items`, `/categories` | admin token | dispatch sync job to the queue |
| GET | `/api/admin/sync/logs`, `/status` | admin token | `sync_logs` history / latest-per-type summary |
| GET | `/api/admin/products` | admin token | all `synced_items` incl. unpublished, filter `q`/`is_published`/`suspended`/`item_type` |
| GET/PUT | `/api/admin/products/{item}` | admin token | curation fields (`is_published`, `display_name`, ...) — upserts `product_display` |
| POST | `/api/admin/products/{item}/ai-draft` | admin token | OpenAI-drafted curation fields + sources; returns draft only, nothing persisted |
| POST/DELETE | `/api/admin/products/{item}/images` | admin token | multipart upload / remove by URL, disk `public` |
| GET | `/api/admin/orders` | admin token | all orders, any customer, filter `status` |
| GET/PATCH | `/api/admin/orders/{order}` | admin token | `PATCH` updates `status` (`pending`/`processing`/`shipped`/`completed`/`cancelled`), queues a customer email on change |

"customer token"/"admin token" mean a Sanctum bearer token issued to the `customers`/`users` table respectively — a token from the wrong table is rejected (403) by a dedicated `customer`/`admin` middleware, since Sanctum's `auth:sanctum` guard alone can't tell the two apart (it's polymorphic — it resolves whichever model actually owns the token, regardless of which guard name gated the route).

## Architecture notes

- **`synced_items` / `synced_categories`** — raw, unfiltered mirrors of Accurate's `item/list.do` / `item-category/list.do`, rewritten on every sync. Never written back to Accurate.
- **`product_display`** — the curation layer (1:1 with `synced_items`). `is_published` gates storefront visibility; `display_category`/`brand` are admin-curated overrides, deliberately decoupled from Accurate's raw (deeply nested, ERP-messy) category tree.
- **`local_orders` / `local_order_items`** — 100% local. Checkout never calls any Accurate write endpoint (`save.do`/`delete.do`); it only reads live stock via `item/detail.do` before creating the order, and snapshots item name/SKU/price at order time so historical orders don't shift if the synced item changes later.
- **`customers` vs `users`** — intentionally separate tables/models. `users` is the admin/backoffice identity; `customers` is the storefront identity. Both can hold Sanctum tokens; dedicated `EnsureCustomer`/`EnsureAdmin` middleware is what actually keeps the two from being usable interchangeably.
- **JSON error responses are always `{"message": "..."}`**, regardless of `APP_DEBUG` — `bootstrap/app.php`'s `withExceptions` strips Laravel's default `exception`/`file`/`trace` keys before they reach any API client, since leaking internal file paths and stack traces to a public API is a real issue, not just a cosmetic one. Full traces still land in `storage/logs/laravel.log` as usual.
- **`/accurate/connect` and `/accurate/callback` are the only unauthenticated routes left** — deliberately, not an oversight. They're full-page browser redirects (can't carry a Bearer token), and the real access control is Accurate's own login page: hitting either route without a genuine Accurate login gets you nothing. Every other Accurate-connection endpoint (`databases`, `databases/select`, `status`) moved under `/api/admin/*` once admin auth existed to gate them.
- **`sync_logs`** — every sync run (scheduled, CLI, or admin-triggered) writes one row (`running` → `success`/`failed`, count, error message). `SyncAccurateItemsJob`/`SyncAccurateCategoriesJob` wrap their existing logic in try/catch to update it, rethrowing so queue retry/failure behavior is unaffected.

Full rationale for all of the above lives in [`PLANNING.md`](../PLANNING.md).

## Useful artisan commands

| Command | Purpose |
|---|---|
| `php artisan accurate:sync-categories --sync\|--dry-run` | sync `item-category/list.do` → `synced_categories` |
| `php artisan accurate:sync-items --sync\|--dry-run` | sync `item/list.do` → `synced_items` |
| `php artisan route:list` | full route table |
| `php artisan migrate` | run pending migrations |
| `php artisan tinker` | manual product curation, ad-hoc queries |

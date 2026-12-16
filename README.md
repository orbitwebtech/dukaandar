# Dukaandar

Dukaandar is a multi-store shop management app. It covers products and variants (with images, SKUs and barcodes), stock and stock history, purchases, customers, orders and invoices, coupons, team members and reports.

It is built with Laravel 13, Inertia.js v3, React 19, Tailwind CSS 4 and Vite 8.

---

## 1. Requirements

| Component | Requirement |
|---|---|
| **PHP** | **8.4 or newer.** The locked Symfony 8 packages need it. |
| **PHP extensions** | Required: `ctype`, `dom`, `fileinfo`, `filter`, `hash`, `iconv`, `json`, `libxml`, `mbstring`, `openssl`, `pcre`, `pdo_mysql`, `session`, `tokenizer`. Recommended: `gd` with JPEG, PNG and WebP support, for product image thumbnails. Optional: `exif`. |
| **Database** | **MySQL 8.0.13 or newer**, or **MariaDB 11.8** (tested with 11.8.9), with the **InnoDB** engine and **utf8mb4**. **MySQL 5.7 and SQLite are NOT supported**; other MariaDB versions are untested. |
| **Composer** | 2.x |
| **Node.js / npm** | **Node 20.19+ or 22.12+**, as Vite 8 requires; **Node 24 LTS is recommended**. Node is only needed to build the frontend. Servers do not need it, because the built files in `public/build` are committed. |
| **Web server** | Apache (the `public/.htaccess` file is included) or nginx. The document root must be the `public/` folder. The app must be served from the **domain root** (e.g. `https://shop.example.com/`), not from a sub-folder. |
| **PHP upload limits** | `upload_max_filesize` at least `2M` and `post_max_size` at least `8M`. A product save can upload up to 5 images, 2 MB each and 6 MB in total. With nginx, also set `client_max_body_size 8m;` or more. |

> **WampServer note:** WampServer ships MySQL *and* MariaDB. Make sure Dukaandar uses **MySQL 8.0.13+** (WampServer's bundled MariaDB is not a tested version), and keep `DB_ENGINE=InnoDB` in `.env`: WampServer's MySQL creates MyISAM tables by default.

---

## 2. Local setup for new developers

### 2.1 Get the code and install dependencies

```bash
git clone https://github.com/orbitwebtech/dukaandar.git
cd dukaandar

composer install
npm install          # .npmrc sets ignore-scripts=true
```

### 2.2 Environment file

```bash
cp .env.example .env         # Windows (cmd): copy .env.example .env
php artisan key:generate
```

Open `.env` and set at least:

| Key | Value |
|---|---|
| `APP_URL` | The URL you open the app with, e.g. `http://127.0.0.1:8000` or `http://dukaandar.test` |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Your MySQL server and database |
| `DB_ENGINE` | Keep `InnoDB`. Never leave it empty (`DB_ENGINE=` breaks table creation). |
| `APP_BUSINESS_TIMEZONE` | The shop's time zone, default `Asia/Kolkata`. "Today", report periods, hours of the day and offer start/end times are read in it. The app's own time zone (`timezone` in `config/app.php`) stays `UTC`: timestamps are stored in UTC. |
| `MAIL_*` | `MAIL_MAILER=log` writes emails to `storage/logs/laravel.log`. New accounts must verify their email address, so configure real SMTP settings anywhere real users sign up. |

Never commit `.env`. `.gitignore` excludes `.env` and every `.env.*` file, except `.env.example`.

### 2.3 Create the database and run the migrations

Create an empty database:

```sql
CREATE DATABASE dukaandar CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Then:

```bash
php artisan migrate
```

Optional demo data (**local development only, never on a real store**):

```bash
php artisan db:seed
```

The seeder creates demo stores, products, customers and orders. It also creates these logins, all with the password `password`:

| Email | Role |
|---|---|
| `admin@dukaandar.in` | Super admin |
| `owner@dukaandar.in` | Organization owner |
| `manager@dukaandar.in` | Store manager |
| `employee@dukaandar.in` | Store employee |

### 2.4 Storage link (product images and logos)

```bash
php artisan storage:link
```

This creates `public/storage`, which points to `storage/app/public`. Without it, product images and store logos do not display. `storage/app/public` must be writable by PHP.

### 2.5 Frontend

The production build in `public/build` is committed, so the app works without building. While working on the frontend:

```bash
npm run dev      # Vite dev server with hot reload (creates public/hot)
npm run build    # production build into public/build
```

- While `public/hot` exists, Laravel loads scripts from the Vite dev server. Stop `npm run dev` (it removes `public/hot`; delete it by hand if it stays) before testing the production build.
- **After changing anything in `resources/js` or `resources/css`, run `npm run build` and commit `public/build`.** That includes new and deleted files, so use `git add -A`.

### 2.6 Run the app

```bash
php artisan serve        # http://127.0.0.1:8000
```

Or point an Apache/WampServer virtual host at the `public/` folder.

`composer run dev` starts the PHP server, the queue listener, the log viewer and Vite together.

**Shortcut for a fresh clone:** `composer run setup` runs `composer install`, copies `.env.example` to `.env` (only if `.env` does not exist yet), generates the app key, runs the migrations, then `npm install` and `npm run build`. It migrates straight away, so **create the database and your `.env` with the right `DB_*` values first**.

### 2.7 Tests

```bash
composer test                        # or: php artisan test
node --test "tests/js/*.test.mjs"    # JavaScript tests
```

- The PHP tests always use an **in-memory SQLite** database, never your MySQL database. They need the `pdo_sqlite`, `gd` (JPEG, PNG, WebP and GIF) and `exif` extensions.
- `tests/Feature/ExampleTest` is a known failure: it expects `/` to return 200, but `/` redirects to the login page (302).
- `tests/js/purchaseExpenseQty.test.mjs` needs Node 22.15 or newer.

---

## 3. Production notes

- `.env`: `APP_ENV=production`, `APP_DEBUG=false`, the real `APP_URL`, `DB_ENGINE=InnoDB`, and real `MAIL_*` settings.
- Sessions, cache and the queue use the database; their tables are created by the migrations. No queue worker or scheduler is needed. The only cron job is the optional WhatsApp one in 3.1.
- Uploaded files live in `storage/app/public`. They are not in Git, so back them up with the database.
- Never copy `public/hot` to a server. If it exists there, every page loads scripts from a dev server and shows a blank page.
- Never deploy by copying a zip of a developer's working folder; deploy from Git.
- **Legal pages:** `/privacy-policy`, `/terms` and `/data-deletion` are public (no login) and linked under the login and register forms. Set `LEGAL_BUSINESS_NAME`, `LEGAL_ADDRESS`, `LEGAL_EMAIL` and `LEGAL_JURISDICTION` in `.env` (a missing one shows as "(not set)"), then run `php artisan optimize`. Give Meta these URLs: Privacy Policy URL (App Review and App settings → Basic), Terms of Service URL, and User data deletion → "Data deletion instructions URL". Have the text checked before relying on it, and change `updated` in `config/legal.php` when the text changes.

### 3.1 WhatsApp (Cloud API, optional)

Stores can connect their own WhatsApp Business app number (Meta "coexistence": the number keeps working in the phone app) and send invoices, review requests and coupons from the website. The feature stays hidden until the three `META_*` keys below are set.

1. **Migration `000048`** creates `whatsapp_accounts`, `whatsapp_templates` and `whatsapp_messages`.
2. **`.env`:**
   - `META_APP_ID`, `META_APP_SECRET`: Dukaandar's Meta app (a Tech Provider app). The secret also verifies the webhook signature, so keep it private.
   - `META_CONFIG_ID`: the Embedded Signup configuration (Meta app → Facebook Login for Business → Configurations).
   - `META_GRAPH_VERSION`: default `v27.0`.
   - `META_WEBHOOK_VERIFY_TOKEN`: any long random string.
   - `WHATSAPP_USE_QUEUE`: keep `false` unless a queue worker runs. Messages are then sent right after the page responds.
3. **Meta app → WhatsApp → Configuration:**
   - Callback URL: `https://<APP_URL host>/webhooks/whatsapp`. The verify token is the one in `.env`.
   - Subscribe to the webhook fields `messages`, `message_template_status_update`, `template_category_update` and `account_update`.
   - Add the site's domain to the app's allowed domains for Facebook Login (Embedded Signup opens from Settings → WhatsApp).
4. **Cron (recommended):** `*/5 * * * * cd /path/to/dukaandar && php artisan whatsapp:send-pending >> /dev/null 2>&1`. It sends any message still waiting after a minute, for example if PHP stopped right after a page response. It marks messages stuck "sending" for 10 minutes as failed, and never sends those again on its own.
5. **Each store** then connects in Settings → WhatsApp and waits for Meta to approve its four message templates (invoice, review request, review request with suggested review, coupon). A store that connected before the fourth one was added gets it by pressing **Refresh** under Message templates. Connecting turns its automatic-sending switches (invoice, coupon) **on**; the store can turn either off (signing up again without disconnecting keeps its choice). Nothing is sent until Meta approves the template. The review request is never automatic: the store presses "Send review request on WhatsApp" on a Delivered order, checks the message in the preview box and presses **Send** (disabled until Meta approves the review template). On the order page a connected store sends the invoice, review request and coupons **only** from its number: each button stays disabled, with the reason, until Meta approves that template, and nothing opens WhatsApp on the device. A store that hasn't connected WhatsApp still opens WhatsApp on its own device instead. Meta charges per message.
6. **Disconnect** (Settings → WhatsApp) deletes the store's access token and templates here and turns its automatic-sending switches off; the store can connect again at any time (which turns them on again). Meta has no API to revoke the token, so the shop also removes Dukaandar in Meta Business Settings → Integrations → Connected apps (and, for a WhatsApp Business app number, in the app: Settings → Account → Business Platform → Disconnect).

### 3.2 Review suggestion

On the order page, the review box has **Suggest a review** (marked **AI**). **Google Gemini** writes a short Google review from the shop name and up to two product names, so it suits any kind of shop. The shop can edit it, press **Try another** or remove it.

- **Setup:** add `GEMINI_API_KEY=` to `.env`, with a free key from Google AI Studio, then rebuild the config cache. Optional: `GEMINI_MODEL` (default `gemini-3.5-flash-lite`) and `GEMINI_TIMEOUT` (seconds, default 15).
- **What is sent to Google:** only the shop name and up to two product names. The customer, their number, the order number and prices are never sent. On Google's free tier, Google may use this content to improve its products (stated in the Privacy Policy, section 4).
- **There is no fallback writer.** "Suggest a review" is disabled, with the reason, when:
  - there is no key;
  - Gemini failed in the last 2 minutes (down, slower than 15 seconds, free limit used up, or an unusable answer). This applies to every shop, because they all share one free quota.
  - the shop has asked 100 times today (its own calendar day).
- A review already written can still be edited and sent while suggestions are disabled. The daily counts and the 2-minute pause are kept in the cache, not in a table.

- **Migration `000049`** creates `review_drafts`, one row per order. The link stays the same when the text changes.
- With a suggestion, the review text itself is in the message, followed by a link to the public page `/r/{token}` instead of the Google review link. There the customer copies the review and opens the shop's Google review link.
  - A connected store sends the template `dukaandar_review_with_text` for this. Meta must approve it separately. Without a suggestion (or after **Remove**) it sends the link-only `dukaandar_review_request`, as before.
  - The review is at most **500 characters**, because Meta limits the whole message to 1024. Line breaks become spaces in the WhatsApp template. A message that would still be too long is refused before sending.
  - Stores without WhatsApp connected get the review text and the page link in their wa.me message.
- The page shows only the shop name and the review text, never the customer or the order. It says "This link is no longer available" (410) if the order or customer is deleted, or if the shop's Google review link isn't an http(s) address. A link without a scheme gets `https://` added.

---

## 4. Deploying and upgrading: important precautions

This release adds **database migrations `000031` to `000048`**. Follow these steps on every existing installation.

- `000031` to `000043`: purchase line items, product archive, SKU uniqueness, stock history, customer and order soft deletes, and optional expense quantity.
- `000044` to `000047` (Offers): the offers tables, offers on orders (`order_offers` and new order / order line columns), per-store lock rows (`store_locks`, filled for every existing store), and quantity tiers on offers.

- `000048` (WhatsApp): the three WhatsApp tables (see 3.1). It only creates new tables.

An installation that already ran the earlier release only needs `000044` to `000048`; step 2 of 4.1 shows which ones are pending.

### 4.1 Before the upgrade

1. **Check the server:** `SELECT VERSION();` must show **MySQL 8.0.13 or newer**, or **MariaDB 11.8**. Also check `SELECT @@innodb_deadlock_detect;` shows `1`: order saves rely on MySQL detecting deadlocks so that the app can retry them.
2. **See which migrations are pending:** `SELECT COUNT(*), MAX(migration) FROM migrations;` (or `php artisan migrate:status`).
3. **Check that every table is InnoDB.** This must return no rows:
   ```sql
   SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND ENGINE <> 'InnoDB';
   ```
4. **Check for duplicate or blank SKUs** (only while `000036` is pending). Migration `000036` refuses to run if any store has a blank SKU, or the same SKU twice. It compares products and variants together, ignoring case and surrounding spaces. It changes nothing when it refuses, but the upgrade stops there. This must return no rows:
   ```sql
   SELECT store_id, TRIM(sku) AS sku_key, COUNT(*) AS uses
   FROM (SELECT store_id, sku FROM products WHERE sku IS NOT NULL
         UNION ALL
         SELECT store_id, sku FROM product_variants WHERE sku IS NOT NULL) AS s
   GROUP BY store_id, TRIM(sku)
   HAVING COUNT(*) > 1 OR sku_key = '';
   ```
5. **Rehearse.** Restore a copy of the production database on the same MySQL version and run the upgrade there first.
6. **Set `APP_BUSINESS_TIMEZONE`** in `.env` if the shop is not in India (the default is `Asia/Kolkata`).
7. **Tell the store users** about behaviour changes:
   - Orders in **Confirmed** status now reserve their stock.
   - Employee and sales roles no longer see the Coupons list.
   - **Offers** (sidebar → Offers) apply automatically on the order form: percentage and fixed-amount offers (also by quantity), Buy X Get Y, and a special price on order value. The **Offer Report** (sidebar → Offer Report) shows the discounts they gave.
   - Team members whose permissions were saved before this release do **not** get the new `offers` permissions. The owner grants them on the Team page (managers created after the update get them by default).
   - If an offer is switched on or off while an order is being saved, that save is refused with "offers changed after its totals were shown"; the user simply saves again.
   - Offer start and end times, "today" and report periods follow the shop's time zone.
   - Open browser tabs must be reloaded after the update.
   - Not in this release (planned later): public offer codes, customer-specific offers, bundles / combos and usage limits.

### 4.2 Upgrade steps (in this order)

```bash
php artisan down                                  # maintenance mode: nobody may use the app during the upgrade
# full backup NOW: mysqldump --single-transaction --routines --triggers <db> > backup.sql
# also copy storage/app/public and .env
git pull --ff-only origin main
composer install --no-dev --optimize-autoloader
rm -f public/hot
# make sure .env contains DB_ENGINE=InnoDB
php artisan optimize:clear                        # BEFORE migrating, so DB_ENGINE is read
php artisan migrate --force --step
php artisan storage:link                          # only if public/storage is missing
php artisan optimize
# reload PHP-FPM / Apache (OPcache), then test through the maintenance secret URL
php artisan up
```

- Keep the site in maintenance mode until **every** migration has run. The new code does not work on the old database, and stock changes made during the migrations would break the stock history.
- If a migration stops, do not improvise:
  - `000036` (SKUs) and `000039` (opening stock) can simply be re-run after fixing the reported data.
  - `000040` (customer soft deletes) can simply be re-run if it stopped half-way, for example its first version on MariaDB, which added `customers.deleted_at` and then failed on the index: `php artisan migrate --force --path=database/migrations/2024_01_01_000040_add_soft_deletes_to_customers.php`. It skips what is already in place and changes no customer row. On MariaDB it adds the helper column `customers.active_flag` (1 = active customer, empty = deleted) for the active-customer WhatsApp unique index.
  - For any other failure, restore the backup.

### 4.3 Rolling back

> ⚠️ **Do NOT use `php artisan migrate:rollback` for this release.**
> Several of these migrations refuse to roll back once the app has been used. In some cases a rollback would drop the new purchase line data before stopping half-way. `000045` refuses once an order has offers, and `000047` once an offer has quantity tiers.
> **The only safe rollback is to restore the database backup together with the previous code version.** Never run the previous code against the upgraded database: deleted orders and customers would reappear, and stock could be restored twice.

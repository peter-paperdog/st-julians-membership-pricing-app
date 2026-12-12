# St Julians Payment Links

WordPress plugin that lets authorised club staff create **single-use, fixed-amount payment links** for
new membership fees, membership renewals and booking deposits. Members pay by card on the payment
provider's page (Stripe Payment Links); the club site never sees card details.

- Staff screen: **wp-admin → Payment links** (an Angular app, built from `projects/staff` in this repo).
- Member page: `https://<site>/?stj_pay=<token>`. It shows what is being paid and forwards to the provider
  only while the link is active.
- Payments are recorded from the provider's webhook, or when staff click **Check payment status**.

## Requirements

- WordPress 6.4+, PHP 8.0+ (production runs PHP 8.3)
- A Stripe account (test mode first)

## Installing on a site

1. Build the staff app (from the repo root): `npm install && npm run build:staff`.
   This writes `wordpress/stjulians-payment-links/admin-app/browser/`. The build output is gitignored,
   so build it before every deploy.
2. Copy the `stjulians-payment-links` folder to `wp-content/plugins/`, without `vendor/`, `tests/`,
   `.phpunit.result.cache`, `composer.*` or `phpunit.xml.dist`. The plugin has no runtime Composer dependencies.
3. Add the configuration below to `wp-config.php`. Secrets live only there, never in the database.
4. Activate the plugin. Activation creates three tables (`wp_stj_payment_requests`, `wp_stj_payment_request_events`,
   `wp_stj_payment_refunds`), gives administrators all three capabilities and schedules the hourly expiry job.
   Updating an active plugin migrates the tables and grants new capabilities on the next page load.
5. In Stripe, add a webhook endpoint `https://<site>/wp-json/stj-payment-links/v1/webhooks/stripe` for the
   `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `charge.refunded`, `refund.created`
   and `refund.updated` events, and put its signing secret in `wp-config.php`.

### wp-config.php

Put these lines above `/* That's all, stop editing! */`, like any other constant. (The plugin reads them only when a request needs them, so lines placed after `require_once ABSPATH . 'wp-settings.php';` also work, but WordPress's convention is above that line.)

```php
define('STJ_PAYLINKS_PROVIDER', 'stripe');
define('STJ_PAYLINKS_STRIPE_SECRET_KEY', 'rk_test_…');   // restricted key preferred; sk_test_… also works
define('STJ_PAYLINKS_STRIPE_WEBHOOK_SECRET', 'whsec_…');

// Only once the club has approved taking real payments, with a live key above:
// define('STJ_PAYLINKS_ALLOW_LIVE', true);

// Optional:
// define('STJ_PAYLINKS_CLUB_NAME', 'St Julians Club');
// define('STJ_PAYLINKS_MAX_PENCE', 1000000);            // highest amount staff may request (default £10,000)
// define('STJ_PAYLINKS_EMAIL_RETENTION_DAYS', 90);      // member emails are erased this long after paid/cancelled
// define('STJ_PAYLINKS_NOTIFY_EMAILS', 'secretary@stjulians.co.uk, office@stjulians.co.uk'); // also told about payments
// define('STJ_PAYLINKS_MEMBER_RECEIPTS', false);        // stop the plugin's own payment receipt to members
// define('STJ_PAYLINKS_LOGO_URL', 'https://…/logo.png');  // pay page logo (same domain); default: the theme's logo
```

A live key without `STJ_PAYLINKS_ALLOW_LIVE` is refused, and the staff screen says why.
The plugin creates a Price (with an inline Product) and a Payment Link for each request, deactivates
links, lists Checkout Sessions, and creates and lists Refunds. So a restricted Stripe key needs write access to
Prices, Products, Payment Links and Refunds, and read access to Checkout Sessions.

### Who can use it

| Capability | Allows |
|---|---|
| `stj_view_payment_links` | See requests, check payment status |
| `stj_manage_payment_links` | Create, cancel, retry, email links |
| `stj_refund_payment_links` | Refund paid requests, in full or in part |

Administrators get all three when the plugin is activated. Give them to other staff roles or users with a role
editor plugin, or with `get_role('editor')->add_cap('stj_manage_payment_links')`.

For staff who only take payments (the club office), give their WordPress user the **Payment staff** role
(`stj_payment_staff`, created on activation and on upgrade). It has all three capabilities and nothing else: the
admin menu shows only Payment links, and they land there after logging in instead of on the WordPress dashboard.

Each request names the person paying (required) and optionally a reference: the membership number for renewals,
an application reference for new members, a booking reference for deposits. "One open request per member" is
matched on the type and reference, or, without a reference, on the type and the name (ignoring case and spaces).

Links expire after the number of days chosen on the form (7, 14, 30 or 90; or never). An hourly WP-Cron job
deactivates expired links, after checking with the provider that they were not paid; the pay page stops
forwarding to the checkout as soon as the date passes. WP-Cron runs on page visits, so on a quiet site add a
real cron job (`wp cron event run --due-now`) if expiry must be exact to the hour.

Refunds made in the Stripe Dashboard appear on the request through the refund webhooks or the
"Check for refunds made elsewhere" button (under Technical details); the plugin always reads the amounts from the Stripe API, not from the event.

### The member's pay page

Members open `https://<site>/?stj_pay=<token>`, a page in the club's look: the logo comes from
`STJ_PAYLINKS_LOGO_URL`, the site logo or the Enfold theme's logo setting, and is used only if it is on the
site's own domain (the page loads nothing from other sites). After paying, Stripe sends the member back to this
page, which asks Stripe straight away (at most every 10 seconds per request) and shows "Payment received"
without waiting for the webhook. Links created before this version return to Stripe's own receipt page instead.

### Staff dashboard

The top of the staff screen shows this month's payments, open links, links expiring within 3 days, the latest
payments and a "Needs attention" list: failed or unconfirmed links, expired links the hourly job has not
deactivated, refunds not confirmed after 5 minutes, and alerts of the last 14 days (wrong amount, paid twice,
paid after cancellation, failed emails).

### Membership fees

For new memberships and renewals the form has a "Work out the fee" panel. It uses the same prices as the public
calculator (`src/app/pricing/membership-pricing.ts` in the Angular workspace): renewals paid before the
membership expires pay the renewal price and later ones the full yearly price, new members also pay the entrance
fee unless they were members before, and full membership becomes country membership beyond 10 miles (the
postcode can be looked up at postcodes.io). Staff can still change the
amount; the calculation is kept in the request's history only while the amount is unchanged.

### Report and CSV export

"Report" on the staff screen totals each payment type over a period (this month, last month, this or last
year, or any dates): payments received, refunds, net, and what is still unpaid now. Payments count on the UK
day they were paid, refunds on the day they were made (for refunds made in the Stripe Dashboard: the day the
plugin found them). Live and test payments are never mixed; the report shows the configured mode by default.

Below the totals the screen lists each payment and refund of the period, linked to its request. "Download CSV" gives one row per payment and refund (refunds negative) for the accounts: UTF-8 with BOM so
Excel shows £ correctly, UK times, no member email addresses, and text cells that could run as a spreadsheet
formula are prefixed with an apostrophe. Every export is recorded in the audit log. Payments of the wrong
amount are not in the report (they are not marked paid); they reach staff as alerts.

### Emails

All emails go out through `wp_mail`, so the site's mailer (e.g. WP Mail SMTP) must work. If it doesn't,
staff can copy the payment request email from the request page instead. A failed send never stops a payment
from being recorded; it shows in the request's history (in red), without the address.

| Email | To | When |
|---|---|---|
| Payment request | member | straight after the link is created (ticked by default on the review step), or when staff press "Email the link" |
| Reminder | member | ticked on the form: 3 days before the link expires (or after 7 days without expiry), once, only while still unpaid; checked by the hourly cron job |
| Receipt | member | when paid, if the request has an email address (turn off with `STJ_PAYLINKS_MEMBER_RECEIPTS` if Stripe's own receipts are enough) |
| Paid | staff | when paid: the request's creator plus `STJ_PAYLINKS_NOTIFY_EMAILS` |
| Alert | staff | payment of the wrong amount, a second payment, payment after cancellation (no member receipt then), refund made in the Stripe Dashboard; each problem once |

Staff emails link to the request in wp-admin and leave out the member's email address.

## Local development

Everything below is local only; the folders it creates are gitignored.

**Database**: an isolated MySQL instance for this project, on port 3317, so other local projects'
databases are not touched:

```bash
mysqld --defaults-file="$PWD/wordpress/local-mysql/my.cnf"     # from the repo root
```

The first time, create the data directory with
`mysqld --initialize-insecure --datadir="$PWD/wordpress/local-mysql/data"` and a `my.cnf` with `datadir`,
`socket`, `port=3317` and `bind-address=127.0.0.1`.

**WordPress** lives in `wordpress/local-wp/`, with the plugin symlinked into `wp-content/plugins/`. Its `wp-config.php` sets:

```php
define('WP_ENVIRONMENT_TYPE', 'local');
define('STJ_PAYLINKS_PROVIDER', 'sandbox');   // built-in fake checkout, no Stripe needed
```

Serve it with `php -S localhost:8091 -t wordpress/local-wp` (or the `local-wp` entry in `.claude/launch.json`).
The local admin login is in `wordpress/LOCAL-WP-CREDENTIALS.txt`.

**The sandbox provider** works only when `WP_ENVIRONMENT_TYPE` is `local` or `development`. Its links open
a fake checkout on the same site, where one click records a payment, so the whole flow runs offline.

**Staff app**: `npm run watch:staff` rebuilds into `admin-app/browser/` on save. Reload the wp-admin page
to pick up changes. Navigating only within the app's `#/…` hash does not reload the page.

### Tests

```bash
cd wordpress/stjulians-payment-links
composer install
WP_ROOT=../local-wp vendor/bin/phpunit                    # all tests
WP_ROOT=../local-wp vendor/bin/phpunit --filter testName  # one test
```

The tests run inside the real WordPress at `WP_ROOT`, use a fake provider, and **empty the plugin's tables**.
`tests/bootstrap.php` refuses to run unless `WP_ENVIRONMENT_TYPE` is `local` or `development`.

# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

The repo holds two separate projects:

1. **Angular pricing app (repo root, `src/`)**: the St Julians Club membership pricing calculator and application form (Angular 22, Angular Material, NgModule-based; its components set `standalone: false`).
2. **WordPress plugin (`wordpress/stjulians-payment-links/`)**: lets authorised staff create single-use, fixed-amount payment links (Stripe) for membership fees and booking deposits. Its README covers install, `wp-config.php` constants and local development.
3. **Staff app (`projects/staff/`)**: the plugin's wp-admin screen, a second project (`staff`) in the same Angular workspace (standalone components, signals, no router: views are `#/`, `#/new`, `#/report`, `#/request/{id}`). It deliberately uses wp-admin's own CSS classes (`button`, `widefat`, `notice`, `form-table`) instead of Angular Material, so it looks native and adds no global styles.

Both apps' components set `changeDetection: ChangeDetectionStrategy.Eager`, the default before Angular 22: the forms bind plain fields with `ngModel` rather than signals. Specs use Vitest's globals (`describe`, `expect`, `vi`) without imports.

## Commands

### Angular (run from repo root)

- `npm start`: dev server on http://localhost:4200 (pricing app)
- `npm run build:staff` / `npm run watch:staff`: build the staff app into `wordpress/stjulians-payment-links/admin-app/browser/` (gitignored, unhashed `main.js`/`polyfills.js`/`styles.css`, which `AdminPage.php` loads by name)
- `npm run test:staff`: the staff app's specs (Vitest with jsdom, single run)
- `npm test`: the pricing app's specs (Vitest with jsdom, single run). To run one spec, pass `--include`, e.g. `npx ng test st-julians-membership-pricing-app --include src/app/services/distance.service.spec.ts --watch=false`
- `npm run build`: production build into `docs/` with base href `/st-julians-membership-pricing-app/`, for GitHub Pages. `angular-cli-ghpages` is set up as the `deploy` target. Plain `ng build` writes to `dist/` instead.
- Production budgets: a component stylesheet over 4kb fails the build (over 2kb gives a warning).

### WordPress plugin (run from `wordpress/stjulians-payment-links/`)

- `composer install`, then `composer test` (PHPUnit 11). For one test: `vendor/bin/phpunit --filter testName` or `vendor/bin/phpunit tests/MoneyTest.php`
- The tests run **inside a real local WordPress**, not mocks: `WP_ROOT=../local-wp vendor/bin/phpunit`. `tests/bootstrap.php` refuses to run unless `WP_ENVIRONMENT_TYPE` is `local` or `development`. The tests empty the plugin's tables, so never point `WP_ROOT` at a live site or at another project's WordPress.
- Local stack (all gitignored): WordPress in `wordpress/local-wp/` (plugin symlinked in, `STJ_PAYLINKS_PROVIDER=sandbox`), served by the `local-wp` entry in `.claude/launch.json` on http://localhost:8091; its own MySQL in `wordpress/local-mysql/` on port 3317, started with `mysqld --defaults-file="$PWD/wordpress/local-mysql/my.cnf"`. Don't use the Homebrew MySQL service's shared data directory for this project. Local admin login: `wordpress/LOCAL-WP-CREDENTIALS.txt`.
- `phpunit.xml.dist` sets `failOnWarning` and `failOnRisky`.

## Angular app architecture

- There are two routes (`app-routing.module.ts`): `''` → `PrecalculationComponent` (the pricing calculator) and `application-form` → `ApplicationFormComponent`. Each route's `data.title` goes through `TitleService` (a BehaviorSubject), which `AppComponent` shows as the page header. The page sets it in its `ngOnInit`, after the header was checked, so `AppComponent` keeps it in a signal (a plain field gives NG0100).
- **The prices and pricing rules live in `pricing/membership-pricing.ts`**: plain TypeScript with no Angular, shared with the staff app's fee calculator (`projects/staff/src/app/fee-calculator.component.ts` imports it across projects). The `Membership` model (`models/membership.ts`) delegates to it; `MembershipService` is an empty stub. The rules:
  - category from the head count: 1 person = individual; 2 people = couple (two adults/seniors, or one of them plus one child, priced as an adult); 3 or more = family.
  - `full` membership becomes `country` when the distance is over `COUNTRY_DISTANCE_MILES` (10); the Club Secretary confirms it.
  - `PRICES` holds the club's published prices (the year is `AppConfig.priceYear`): a join table and a renewal table (paid in full before the membership expires; late renewals pay the join price), each with individual adult/senior prices and family prices by head count. A couple pays two individual prices; seniors pay no entrance fee. `calculateCosts()` uses the join prices and adds the entrance fee unless the person is a past member; for country memberships it also returns `*_original`, the full-membership price shown as the price before the discount. `renewalCost()` gives the renewal price.
  - `membership-pricing.spec.ts` checks the published price lists themselves, copied from the club's documents.
  - `membership-pricing.fixture.ts` pins the price of every household the calculator offers; a deliberate price change updates it in the same commit.
- Distance: the postcode is checked by `ukPostcodeValidator` and looked up at postcodes.io (`PostcodeService`). `DistanceService` then computes the haversine distance in miles from the club's location (`CLUB_COORDINATES`, also exposed as `AppConfig.baseCoordinates`).
- The page components' specs share their TestBed setup in `src/app/components/test-setup.ts` (forms, Material, a mocked HttpClient and a stub `ActivatedRoute`); postcodes.io calls are flushed through `HttpTestingController`.
- The postcode field takes up to 8 characters, so the space fits. As people type it is uppercased and repeated spaces collapse; postcodes.io is queried without the space. `ukPostcodeValidator` ignores surrounding spaces and leaves an empty value to `required`.
- The calculator recalculates whenever the form changes and the whole form is valid. On submit it passes all the form values to `/application-form` as **query params**. The application form rebuilds a `Membership` from those params (they arrive as strings: `pastMember` and `nanny` are `'true'`/`'false'`) and builds one form group per person, following the club's paper form. A visit without a valid household sends people to the calculator. Submitting shows `ApplicationSheetComponent`, a printable copy of the paper form that the applicant signs and sends to the Club Secretary: nothing is sent or stored. `AppComponent`'s print styles hide the header and footer. Dates of birth are checked against the rate chosen (`validators/age.ts`).
- `currency-formatter.pipe.ts` is in `src/app/`. Recent commit messages say it moved to a `pipes/` directory, but that move is not in the tree.

## WordPress plugin architecture

- `stjulians-payment-links.php` sets up a PSR-4-style autoloader for `StJulians\PaymentLinks\` → `src/` (Composer is only used for dev tools). It also defines the capabilities `stj_view_payment_links` and `stj_manage_payment_links`, which are given to administrators when the plugin is activated.
- `Plugin::boot()` wires everything together: it migrates the schema when `Schema::VERSION` changes, registers the REST controllers, `PayPage` (the public pay page, on `template_redirect`) and `AdminPage`, and registers `SandboxCheckout` only when the provider is `sandbox`. `Plugin::service()` holds a single shared `PaymentRequestService`; tests swap it out with `Plugin::setService()`.
- **`PaymentRequestService` is the core**, and its guarantees are documented at the top of the class. Keep them when you change it:
  - Idempotency key on create: re-submitting the same form returns the existing request, and the same key with different details is an error.
  - Each request has at most one provider link. Each type + reference has at most one open request, unless staff pass `replace_request_ids`. In that case the old requests are cancelled *before* the new link is created.
  - Statuses are `creating` → `active` / `failed` → `paid` / `cancelled`, and every change goes through `Repository::transition($id, $fromStatuses, $changes)`, a conditional update. A provider error that is not definitive leaves the request in `creating` as "unconfirmed" so that a retry repeats the same provider idempotency key. `canSafelyRepeat()` limits how long a retry is allowed.
  - A request is marked paid only from provider data (webhook, status refresh, or a check before cancelling), and the amount and currency must match. A mismatch, a duplicate payment, or a payment after cancellation is recorded as an event and does not change the status silently.
  - Emails (`EmailTemplate`, sent by `Notifier`, which never throws) go out only after the conditional update that changed the state, so each is sent once; a failed send is recorded as an event and never blocks the change. Tests capture all mail through `pre_wp_mail` (`$this->mails` in `TestCase`).
  - Every action writes an audit event (`Repository::addEvent`). Member emails are erased after the retention period by a daily cron job (`Plugin::RETENTION_HOOK`).
- Providers implement `Provider\Provider`: `StripeProvider`, plus `SandboxProvider` for local/dev environments only. `ProviderFactory` chooses one from **wp-config.php constants only**; secrets are never stored in the DB or sent to the browser. The constants are `STJ_PAYLINKS_PROVIDER` (`stripe` | `sandbox`), `STJ_PAYLINKS_STRIPE_SECRET_KEY`, `STJ_PAYLINKS_STRIPE_WEBHOOK_SECRET`, `STJ_PAYLINKS_ALLOW_LIVE` (live keys are refused without it), and the optional `STJ_PAYLINKS_CLUB_NAME`, `STJ_PAYLINKS_MAX_PENCE`, `STJ_PAYLINKS_EMAIL_RETENTION_DAYS`, `STJ_PAYLINKS_NOTIFY_EMAILS`, `STJ_PAYLINKS_MEMBER_RECEIPTS` and `STJ_PAYLINKS_LOGO_URL`. A request records which provider and mode created it, and the service refuses to manage it if the configured provider has changed since.
- REST namespace `stj-payment-links/v1`: `/config`, `/requests` (GET list / POST create), `/requests/preview`, `/requests/{id}`, `/requests/{id}/{cancel|retry|refresh|send-email|refund}`, `/dashboard` (`Dashboard`), `/reports/summary` and `/reports/export` (`Report`: cash basis per UK day, one provider mode at a time; the export returns the CSV inside JSON and is audited as `report_exported`), and `/webhooks/stripe`, which is public and checked by signature. Permissions use the two capabilities above.
- Each request has a required `member_name` (Schema v4) and an optional `member_reference`; without a reference, the open-request check matches the type plus the name (`Repository::sameMember`). The staff app shows `display_name` (the name, or the reference for old rows) and emails the link straight after creating it unless staff untick that.
- `Plugin::STAFF_ROLE` (`stj_payment_staff`, "Payment staff") has only the plugin's capabilities; such users see only the Payment links menu and are redirected there on login and from the dashboard.
- Amounts are stored as integer pence in GBP; see `Money`. Request types and their rules (for example, a new membership requires the Club Secretary's approval) are in `RequestType`.
- **Staff UI**: `AdminPage` renders a JSON config script (`restRoot`, `nonce`) and `<stj-payment-links-root>`, then loads the built staff app. Same origin: the app authenticates with the WP login cookie plus the `X-WP-Nonce` header (`projects/staff/src/app/api.service.ts`). REST errors arrive as WP_Error JSON (`code`, `message`, `data.status`, and `data.fields` for validation errors); `toApiError` normalises them. Create is two-step: `POST /requests/preview` returns the summary, open/recently-paid requests and an idempotency key, which `POST /requests` must send back.
- Tests extend `tests/Support/TestCase.php`, which clears the plugin's tables and creates staff and subscriber users. They use `tests/Support/FakeProvider.php`, which can queue timeouts, rejections and "created but the response was lost" cases.

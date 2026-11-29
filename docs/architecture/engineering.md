---
title: Engineering
---

# Engineering

## Platform

| | Minimum | Why |
|---|---|---|
| WordPress | 7.0 | |
| PHP | 8.3 | PHP 8.2's security support ends on 31 December 2026 |
| Database | MariaDB 10.3 | The ceiling of IVK's current host |

- **The database target is MariaDB 10.3 and later.** No features newer than
  10.3 are used, e.g. `JSON_TABLE`, `INSERT … RETURNING` or `SKIP LOCKED`.
- **Production today:** REFISZ runs on Hostinger with MariaDB 11.8 and PHP
  8.2, switchable to 8.3 at any time. IVK runs on shared hosting with MariaDB
  5.5 and PHP 8.1. Before go-live there, the IVK site moves to a new MariaDB
  10.3 database, and the hosting account switches to PHP 8.3; the version
  applies to all seven sites on the account, so they are checked first. IVK's
  host is not ours to choose, so its limits are fixed for now.
- **What follows:** no SQL feature, PHP function or WordPress API newer than
  these minimums is used.
- **SQLite (WordPress Playground) is never built for.** It is used only for
  Playground previews; anything that fails on SQLite is tested on MariaDB
  only. Known differences: SQLite stores `DECIMAL` as a float, lacks
  `LAST_INSERT_ID(expr)` and MariaDB's collations, and aborts the whole
  transaction on a failed statement. The runner sends no isolation or
  lock-wait statement there.
- **PHP's error log lies outside the web root and is rotated, keeping 30
  days.** It may hold personal data
  ([Foundation](foundation.md#the-error-log)). The host sets this up, either
  in its own PHP configuration, or with `WP_DEBUG_LOG` set to a path (which
  needs `WP_DEBUG` on and `WP_DEBUG_DISPLAY` off); never the default
  `wp-content/debug.log`. A site warning and a Site Health test catch
  a log under the web root; rotation cannot be checked from the plugin.

## Database

- **Hungarian sorting by collation:** `utf8mb4_hungarian_ci` on our text
  columns; no PHP-side collation or stored sort keys. It sorts ö/ő after o and
  ü/ű after u, which WordPress's default collation gets wrong (Öröm before
  Ottó). **Known deviations, accepted:** it has no digraphs, so cs, dz, dzs,
  gy, ly, ny, sz, ty and zs sort as two letters (Csaba before Cukor and
  Czakó, Zsolt before Zuhany), doubled forms are not expanded (Asszony before
  Aszalós), and Adam and Ádám tie. Gy, ny, sz and the like mostly come out
  right because y and z sort late. Every MariaDB collation has these
  deviations; sorting stays indexable and free. Columns compared exactly
  (secrets, field keys, currency codes) use `utf8mb4_nopad_bin` instead.
- **Accent-insensitive search:** under `utf8mb4_hungarian_ci`, o ≠ ö and
  u ≠ ü, so search conditions use an accent-blind collation
  (`utf8mb4_unicode_520_ci`) in the predicate. Searches stay within one event,
  so their cost is bounded.
- **Every table and text column declares `CHARACTER SET utf8mb4` and its
  collation explicitly.** Defaults differ: 10.3's server default is latin1, and
  a table without `COLLATE` gets the character set's default collation, not
  the database's.
- **The database does not validate values.** WordPress turns off strict mode,
  so an overflowing `DECIMAL` is clamped and a bad number becomes 0 with only a
  warning, and MariaDB 10.3 accepts invalid JSON. Values are validated in PHP
  before they are written.
- **Indexes are checked after creation:** an over-long index silently becomes
  a prefix index (or, on 11.8, a hash index for a unique key), so a schema
  test compares the created indexes with the declared ones.
- **Not available on 10.3** besides the features named above:
  `JSON_ARRAYAGG`, `JSON_OBJECTAGG`.
- **Locking:** locks are taken in one fixed order
  ([Foundation](foundation.md#lock-order)). The capacity check's `FOR UPDATE`
  on the event row is the first read of the submit transaction, as the lock
  order requires.
- **Isolation:** each run's transaction is READ COMMITTED, so a plain read
  after a waited lock sees what the other transaction committed. Binary logging
  with `binlog_format=STATEMENT` is refused
  ([Foundation](foundation.md#the-use-case-runner)).
- **Retryable database errors:** deadlock (1213), lock-wait timeout (1205),
  "record has changed since last read" (1020, 11.8) and a duplicate key on a
  reference-code collision (1062). The runner always issues an explicit
  rollback, because some of these leave the transaction open. A reconnect
  detected inside a run (wpdb re-sent a statement after errno 2006) is retried
  too, unless it came at the commit and the new connection finds the
  attempt's audit entry: then the transaction committed and the run succeeds.
- **Per-event cost is tested:** an integration test seeds many events and
  checks each per-event query's plan with `EXPLAIN`; a query that examines
  rows outside its own event fails the build
  ([Foundation](foundation.md#entities-repositories-and-queries)).
- **Schema:** each module owns and migrates its own tables; production data
  exists, so every change ships an upgrade path
  ([Modules](modules-and-extensions.md#schema-ownership)).

## WordPress surfaces

- **REST follows WordPress core conventions** (paging, search, sorting,
  totals, schemas). The admin screens use WordPress's admin components
  (DataViews, DataForm); admin tables read our own REST routes, which follow
  core's paging conventions, without core-data entities.
- **A page that changes majorly is rendered in PHP:** the server renders the page, and only its dynamic parts
  re-render in the browser (on a save, for example). Existing pages are not
  reworked for this before launch. The event's mail page („Levelek”) was
  rebuilt this way; the grid, its detail panel and the site's mail page
  („Levelezés”) are React apps on our REST routes; the site's mail page adds,
  in PHP, a WordPress settings form for the hourly mail budget
  ([Mail](mail.md#sending)).
- **Admin actions are also WordPress abilities** (record a payment, answer
  a request, apply money settings, admit from the waitlist, send a manual
  mail, …): schema-checked input, permission checks and REST access come from
  WordPress. A screen and the command line call the same ability. Admin table
  data stays on our own REST API.
- **Block editor** for forms and mail templates (field definitions: not built
  yet); the **Interactivity API** for public forms. The exceptions are two
  `@wordpress/components` Modals: the draft-claim popup, loaded only on a page
  with a pending claim (owner ruling 2026-11-17), and the registrant's
  withdrawal confirmation on the status block, loaded only where it shows a
  withdraw button (owner ruling 2026-11-28).
- **Participant pages follow the site's theme, with only a neutral base
  of their own**, except the draft-claim popup and the withdrawal
  confirmation, which keep WordPress's Modal look. Kaláka content is authored
  only in the block editor (forms, mail templates, participant pages; field
  definitions too, not built yet); a page builder only places a form or a
  participant block, through its shortcode
  ([Forms](events-and-forms.md#forms-implementation)). Kaláka adds logic and
  dynamic data through its own blocks, and a block and its shortcode render
  the same way. Markup is
  semantic (`label`, `fieldset`, `input`, `button`) and uses WordPress's
  element classes such as `wp-element-button`; blocks declare the standard
  block supports. Kaláka's CSS is the structure (layout, hidden branches,
  error state, what a control needs to work) plus a **neutral base that
  follows the theme, in the `kalaka` layer**, for Kaláka's own controls: it
  looks right on any sane theme by itself and is easy to restyle. Fonts and
  colours are inherited (`currentColor`, the theme's `--wp--preset--…`
  values with neutral fallbacks), borders are a faded text colour, and there
  are no shadows, big radii or browser-default buttons, and no outlines: a
  focus ring is the one allowed outline. Every base rule is in the CSS
  cascade layer `kalaka` with zero-specificity `:where()` selectors, so the
  theme's and the site's CSS always win for the look without `!important`;
  the structure stays. The base reads a few documented `--kalaka-…` custom
  properties that a site or a theme adapter sets.
- **The error colour** is the theme's where the theme has one, otherwise a
  fixed red.
- **Theme adapters** cover themes that style their own components instead of
  WordPress's: an extension per theme, through the typed theme-adapter point
  ([Modules](modules-and-extensions.md#the-extension-surface)). Core keeps
  producing the markup; the adapter supplies classes, a wrapper choice and
  the error colour, and maps the base's `--kalaka-…` properties and classes
  onto the theme's look in its own stylesheet. The first is for **Divi 4 and Divi 5**, which the
  two organizations run ([Extensions in view](modules-and-extensions.md#extensions-in-view)).
  It keeps visible labels and the browser's own radio buttons and
  checkboxes, which Divi's own form hides from the keyboard. Other themes come
  later.
- **WordPress primitives are preferred** wherever they fit: `WP_Error`, Site
  Health, the `Requires Plugins` header, the privacy export and erase tools,
  post passwords.

## Repository layout

```
plugins/
  kalaka/                 core plugin
    kalaka.php
    uninstall.php
    README.md             layout rules, WordPress concept → file map, entry points
    composer.json         kalaka/core, Kalaka\ → src/
    build/                git-ignored, shipped in the zip
    src/<Module>/…        Kalaka\<Module>\…
    tests/unit/
    tests/integration/
    tests/js/             Jest
  kalaka-woocommerce/     an extension plugin, same shape
VERSION                   the one version number
bin/                      build, version check, Playground smoke, deptrac helper, the site's chart
dist/                     git-ignored: the built zips
composer.json             development tools only
package.json              development tools only
phpstan.neon.dist, phpcs.xml.dist, deptrac.yaml   for all plugins
docs/                     these pages (kalaka.dev, built by GitHub Actions)
internal/                 git-ignored: drafts, spikes, source material
```

- Each plugin has its own `composer.json`; the root `composer.json` and
  `package.json` hold development tools only.
- Bundled PHP libraries are prefixed per plugin with Strauss
  ([Modules](modules-and-extensions.md#bundled-libraries)).
- No `languages/`, Text Domain or `readme.txt` (Hungarian only, not listed on
  wordpress.org); no Loader class and no `index.php` placeholder files.

### Inside a module: grouped by domain

Modules are grouped by domain, not by layer (close to GiveWP's domain-first
layout, without its folders sorted by kind and without a DI container).

```
src/Registrations/
  Module.php                    entry point
  README.md
  Registration.php              the main noun and its use cases at the root
  RegistrationList.php
  RegistrationRepository.php
  SubmitRegistration.php
  Api/
    RegistrationKey.php
  Preset/                       another noun: its own folder
    Preset.php
    PresetRepository.php
    SavePreset.php
    Rest/                       an entry point that belongs only to presets
      PresetsController.php
  Waitlist/
    AdmitFromWaitlist.php
  Rest/
    RegistrationsController.php
  Blocks/
    registration-status/
```

- **Every module's entry point is `Module.php`** (`final class Module extends
  AbstractModule`), in core and in extensions alike, and it is the only place
  a module hooks into WordPress. `Module.php` and `README.md` are the two files
  to open first in any module.
- **The module's main noun and its use cases sit at the module root:** the
  record, its repository, its list query, and the use cases that change it.
- **Every other noun gets its own folder** with its own record, repository,
  list and use cases. A use case lives with the noun it changes; if it changes
  several, it goes with the main one.
- **The same rules apply inside a noun folder:** it can have its own sub-noun
  folders, and its own WordPress entry-point folders when those belong only to
  that noun.
- **The only folders that are not nouns:**
  - `Api/`: the PHP contract for other modules and extensions (not the REST
    API);
  - WordPress entry points, named as WordPress names them and created only
    when needed: `Rest/`, `Cli/`, `Blocks/<block-name>/` (`block.json`,
    `render.php`, `edit.js`, `view.js`, laid out as `create-block` does).
- Repositories are named `<Entity>Repository`.
- Extension plugins have the same shape.
- **Layers are not folders.** deptrac checks the boundary between modules (a
  module uses another only through its `Api` namespace), a few boundaries
  inside modules (Forms' form engine uses only Foundation's `Api`, its own
  contract, WordPress and brick/math), and layers by base class and name: use
  cases implement `UseCase`, repositories and queries extend their bases, and
  `Rest/`, `Cli/` and `Blocks/` reach only use cases and queries, never a
  repository ([Static checks](#static-checks)).

### Builds

- **PHP is buildless:** PSR-4 autoloading straight from `src/`. The PHP build
  only packages, and Strauss touches only bundled libraries.
- **One JavaScript build command for everything:** `npm run build` runs one
  `@wordpress/scripts` build per plugin that has JavaScript (core, then
  `kalaka-ranking` and `kalaka-support`), covering all JavaScript, including
  the Interactivity API `view.js` files (built as script modules). There are
  no buildless modules alongside built scripts. During development
  `npm start` runs core's in watch mode, and an extension plugin has its own
  watch script (`npm run start:ranking`, `npm run start:support`).
- **Source maps** are part of the build and ship in the zip, so the shipped
  JavaScript stays readable.
- **`@wordpress/scripts`** scans `src/` for `block.json` (with
  `--webpack-copy-php`); blocks are registered from `build/`. The root
  `webpack.config.js` adds the scripts no `block.json` names: the admin apps,
  the draft-claim popup and the withdrawal dialog.
- **The admin apps** live in `src/Admin/app/` (the grid, the mail pages).
  If they grow large they can move to a top-level `client/admin/`.

## Code style

- **PER Coding Style** (the successor of PSR-12). WordPress's formatting rules
  (Yoda conditions, spaces inside parentheses, snake_case methods) do not
  apply.
- **From the WordPress coding standard, only the rules that catch real bugs or
  security problems:**
  - escaping output;
  - sanitizing input;
  - nonce checks;
  - prepared SQL;
  - no direct database queries outside Foundation's `Statements` class, which
    the repositories and query classes use;
  - WordPress functions preferred over PHP ones where WordPress has its own
    (e.g. `wp_json_encode`, `wp_remote_get`).
- PHPCS runs this mixed ruleset.

## Static checks

- **PHPStan** with WordPress stubs.
- **deptrac** enforces module and plugin boundaries: a module uses another
  only through its `Kalaka\<Module>\Api\…` namespace. Layer rules by
  interface, base class and name join as those classes appear.
- **Direct database access** (`$wpdb`) outside Foundation's `Statements` class
  is caught by PHPCS's direct-query rule ([Code style](#code-style)); deptrac
  cannot see a `global $wpdb` cheaply. The rule's only `exclude-pattern` is
  that class, and a test refuses any file that silences the rule.
- **Admin reads registration data only through the view query**
  ([Foundation](foundation.md#views-and-grants)). deptrac enforces it: Admin
  and the admin-side entry points may use registration data only through the
  view-query class, full-access code paths are a named layer of their own,
  and a test checks that only the view query names a registration table.
- **Error handling has one route each,** checked by unit tests that read the
  source with PHP's tokenizer:
  `register_rest_route` is called only inside the error boundary, every
  WP-CLI command method runs its body through the boundary, and `error_log()`
  is called only by Foundation's error-log writer
  ([Foundation](foundation.md#errors)).
- **Backward-compatibility check** of the public API against the last release,
  from the end of the alpha phase
  ([Modules](modules-and-extensions.md#alpha-phase)); the tool is chosen then
  (e.g. `roave/backward-compatibility-check`).

## Tests

- **`tests/unit`** runs without WordPress, where code is naturally free of it
  (e.g. money arithmetic).
- **`tests/integration`** runs with WordPress loaded, on MariaDB, in wp-env.
  Most tests are integration tests.
- **`tests/js`** holds the Jest tests of the JavaScript, run with jsdom
  (`npm run test:js`).
- **Integration tests run on MariaDB 11.8 and 10.3,** with PHP 8.3 and the
  latest PHP 8.x (8.5 today).
- **SQLite is only a smoke test:** Playground starts and loads the seed.
- **Time** is controlled through a fixed clock
  ([Foundation](foundation.md#cross-cutting-rules)).

## Fixtures

- **One seed: our own `wp kalaka seed` command.** It creates WordPress users
  per role with WordPress functions, and our own data (realistic anonymized
  registrations) through our use cases.
- The Playground blueprint runs the same command.
- During development the schema is dropped and recreated freely.

## Build and CI

- **One build script produces a zip per plugin:** Composer installs without
  development dependencies, Strauss prefixes the libraries, the JavaScript
  build runs, development files are left out, and the one version, kept in
  the root `VERSION` file, is copied into every plugin header and into
  `KALAKA_VERSION`. A check fails when they differ.
- **CI on every pull request:** static checks, unit tests, the JavaScript
  job (ESLint and the Jest tests), integration tests (the database and PHP
  matrix above), the Playground smoke test, the zips and
  a Playground preview link; the compatibility check joins when alpha ends.
- **Deployment to IVK's live site is a workflow started by hand**
  (`deploy-ivk.yml`, a dry run by default). It builds the zips with the same
  script and swaps each plugin folder on the host over SSH. The previous
  copies are kept outside `wp-content/plugins`. The boot-time schema upgrade
  runs inside the deployment, and the page cache and Divi's `et-cache` are
  emptied. It never activates a plugin. Its secrets belong to an environment
  that only `main` may deploy to.

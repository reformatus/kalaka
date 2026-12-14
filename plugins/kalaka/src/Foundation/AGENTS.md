# Foundation

Foundation is the runner, audit, clock, Money, evaluation and module registry
([Core modules](../../../../docs/architecture/modules-and-extensions.md#core-modules)).

## Sections it implements

- foundation.md: [Layers](../../../../docs/architecture/foundation.md#layers),
  [Two sides, one machinery](../../../../docs/architecture/foundation.md#two-sides-one-machinery),
  [The use-case runner](../../../../docs/architecture/foundation.md#the-use-case-runner) with
  [Lock order](../../../../docs/architecture/foundation.md#lock-order),
  [Errors](../../../../docs/architecture/foundation.md#errors),
  [Entities, repositories and queries](../../../../docs/architecture/foundation.md#entities-repositories-and-queries),
  [Audit](../../../../docs/architecture/foundation.md#audit),
  [Failures](../../../../docs/architecture/foundation.md#failures),
  [Deferred work](../../../../docs/architecture/foundation.md#deferred-work),
  [Evaluation](../../../../docs/architecture/foundation.md#evaluation),
  [Facts, decisions and computed values](../../../../docs/architecture/foundation.md#facts-decisions-and-computed-values),
  the Time, Money and Language rows of [Cross-cutting rules](../../../../docs/architecture/foundation.md#cross-cutting-rules).
- mail.md: the periodic run's part of [Sending](../../../../docs/architecture/mail.md#sending) (no sender run in an interactive request).
- engineering.md: [Static checks](../../../../docs/architecture/engineering.md#static-checks), [Fixtures](../../../../docs/architecture/engineering.md#fixtures).
- money.md: [Amounts](../../../../docs/architecture/money.md#amounts).
- modules-and-extensions.md: [The Module interface](../../../../docs/architecture/modules-and-extensions.md#the-module-interface),
  [Bundled libraries](../../../../docs/architecture/modules-and-extensions.md#bundled-libraries),
  [Schema ownership](../../../../docs/architecture/modules-and-extensions.md#schema-ownership),
  [Version check](../../../../docs/architecture/modules-and-extensions.md#version-check),
  [Failure isolation](../../../../docs/architecture/modules-and-extensions.md#failure-isolation).

## Invariants

- Use cases are the only entry point for writes, and the runner is the only
  code that begins, commits or rolls back a transaction.
- One transaction per use case; nested use cases join it. Any exception rolls
  back the whole use case with an explicit rollback; code never continues
  after catching a database error.
- Retryable errors are retried from scratch at the outermost run only; a
  nested run never commits, retries or rolls back on its own, and the first
  error in a nested run ends the whole use case.
- A database error inside a run is recorded as the run's failure, as a nested
  run's error is. After it, or after a caught nested error, the context
  refuses writes, locks and nested runs, and the recorded error decides the
  outcome.
- Each outermost attempt's transaction is READ COMMITTED and waits at most
  5 s for a lock; a reconnect inside a run fails the attempt as retryable,
  except at the commit when the new connection finds the attempt's audit
  entry, which proves the commit; while binary logging runs with
  `binlog_format=STATEMENT`, every use case is refused before its transaction
  and the periodic run does not run.
- Locks are taken in the lock order; the guard refuses a lower level after a
  higher one, and a lower key within the event, quota or registration level,
  for every repository read `FOR UPDATE` and write.
  `Api\UseCase\LockOrder::compare()` is the guard's key order for a use case that locks several rows of one
  level.
- The boot records every booted module's per-event actions
  (`Module::capabilities()`) as the `ActionCatalogue`, in boot order; a
  malformed name (`kalaka_` and a lowercase identifier, at most 64
  characters) or one already offered fails that module's load.
- A plugin's declared names (`Api\Naming`) live in that plugin's one option, `kalaka_<module id>_names`, written
  only by WordPress's Settings API through `NamesScreen`; an empty or whitespace-only value is the declared default,
  a refusal (an undeclared key, a non-text value, over `PluginNames::MAX_LENGTH`) is `InvalidInput`, and the read
  never throws on what is stored. Names are read where they are shown, never copied into a table.
- A query reads WordPress's users tables only through `usersTable()` and
  `capabilitiesMetaKey()`, with plain statements that fire no hook.
- The admin-side coarse permission check is Admin's (`Admin\Api\AdminAccess`),
  called by the runner before the transaction; Foundation holds no interface
  or default for it and decides only the side match and the portal side itself.
- On the portal side a `PublicUseCase` names no registration and passes for
  any portal-side actor; a `GuestActor` carries no identity and passes only a
  public use case.
- Inside the transaction only our own tables are written: no WordPress
  function that fires hooks or fills WordPress caches. WordPress-side steps
  run after commit and are safe to repeat; a nudge's failure is only logged,
  and an outside call keeps its outcome on its own record through its own use
  cases. Whatever escapes a step is logged and the remaining steps run.
- Outside a use case our code only reads, writes WordPress-owned data, or runs
  development-only tools; it never writes our tables, except the schema
  upgrade, whose failure is a failed load.
- Every entry point (REST route, WP-CLI command method, background hook,
  rendered page or block) runs through `Api\Entry\Boundary`: a
  `KalakaException` is shown as it is, anything else is logged and shown as a
  `SystemFailure`. REST routes are registered only through it. A WP-CLI
  command's own refusal is a `CommandFailure`, shown and not logged.
- Every error response carries the correlation ID; only a 500 shows it to the
  person, as the `Hibaazonosító` line.
- A 500's context (`SiteClosed` included) never reaches the person: REST,
  rendered output and the admin show `publicMessage()`, its default text;
  only the error log, the audit and WP-CLI (`operatorMessage()`) carry it.
- Only Foundation's error-log writer calls `error_log()`; other modules reach
  it through the boundary (`Boundary::report()` for a failure they handled);
  a line holds what failed, the correlation ID and the full exception chain
  (class, code, message).
- Use cases never read the current user; the delivery layer resolves the
  actor and passes it in.
- Errors are `KalakaException`s carrying their Hungarian default text; no
  result type, no code-to-text mapping.
- Only the runner writes `kalaka_audit_entries` and `kalaka_audit_subjects`:
  one entry per audited use case, in its transaction before the commit, or,
  when it failed, after the rollback in a transaction of its own; PHP's error
  log only when that write fails, or when writing it could keep or commit work
  that is not the use case's own: a failed rollback with no new connection, or
  a transaction another plugin left open.
- A top-level run of a `PreviewableUseCase` that is a preview (`isPreview()`) writes nothing, so the runner
  evaluates and audits nothing for it when it succeeds (a refused preview is audited as any refusal); a preview
  that touched a registration fails. No use case decides this itself.
- A failed entry holds no changes, no input values and no reason; the context
  a thrower adds to a `KalakaException` names rules and record keys, never a
  submitted field value, a person's data or a secret; a secret never reaches
  an entry (masked in the changes), and our own code never writes one into a
  log line.
- The current time comes from the `Clock` (`Context::now()` inside a use case,
  `Runner::current()->clock()` for a read outside one),
  never from `time()`, `current_time()` or `new DateTimeImmutable('now')`.
- `Api` is the contract: Foundation's own classes sit at the module root and
  `Foundation\Api` may use them (deptrac lets each module's `Api` use its own
  module and never another module's root); a class in an `Api` marked
  `@internal` is not contract, and no new one is added.
- Any load failure closes the site (`LoadState`): the boot records its
  outcome, and a module's late check may only add a failure
  (`LoadState::close()`); nothing reopens it. Every public entry point calls `requireOpen()`, which refuses
  with `SiteClosed`; background work skips; the runner refuses every use case
  with `SiteClosed` before its transaction, writing no failed audit entry; admins can still read. The
  failures, the boot's and the late checks' together under one fingerprint, are logged when they start
  or change, not on every request, by the boot on `wp_loaded` at `PHP_INT_MAX` (at once when it has
  already fired); `close()` never logs. A late check runs on every request that reaches `wp_loaded`, at a
  priority below `PHP_INT_MAX`, so a request without it does not forget its failure.
- Amounts are `Money`, never floats or raw strings in arithmetic, and every
  amount carries its `Currency`.
- Inside Foundation only `Foundation\Api\Money` uses `Kalaka\Vendor\Brick\Math`
  (deptrac: the `Foundation Api` layer); `Money`'s public methods never take or
  return a brick/math type. The library's other user is Forms' condition
  evaluator (Forms `AGENTS.md`).
- Every outstanding check (confirmation threshold, "nothing due", fully paid)
  uses `countsAsZero()`; payment requests use `roundedUpToPayableUnit()`.
- `$wpdb` runs statements only in `Foundation\Database\Statements`; the
  repository and query bases, the runner, the audit writer and the
  development drop go through it. PHPCS exempts that one file, and a test
  refuses any file that silences the direct-query rule.
- The seed writes our tables only through use cases run as the `CliActor`
  without a user, and WordPress data only with WordPress functions outside
  any use case; the development drop drops only the tables a module declares
  in its `Schema`; both refuse unless the environment type is `local` or
  `development`.
- Repositories write only through `upsert()`, `insert()` and `delete()` with
  the running use case's `Context`; the audit diff and the touched
  registrations come from the base, never from the caller, except that
  `EvaluateRegistration` marks the registration it is asked to evaluate.
  Append-only repositories never update or delete.
- `upsert()` returns the object to keep: the given object keeps its old
  version, and upserting it again conflicts.
- The object cache holds rows and is cleared after every rollback and when an
  outermost attempt begins, so two loaded objects of one row never share
  changes. A use case that runs a nested use case which writes a record it
  holds loads that record again before writing it.
- A query class runs one statement per record type per list (no N+1), and
  every per-event query has a per-event cost test.
- Only the evaluation writes `kalaka_decisions`; its records are append-only
  and nobody sets a decision directly. The current state of a kind is its
  latest record.
- A decision kind is declared with a Hungarian label and its states, each
  with a Hungarian label, and an icon and tone for each state (`marks()`);
  the grid and the registration's detail show those for every kind. A kind
  may declare a base state (`DecisionDefault`) for the statuses it is defined
  for: no record reads as it there, and any other status reads no state. It
  is never written; `Decisions` applies it in PHP and
  `DecisionTables::stateOf()` in SQL, the one read every view column, filter,
  sort and aggregate uses. The evaluation's rules read the records.
- A decision rule returns its transitions (none, one, or more in order) and
  never writes; core writes each one that changes the state or the effective time it judged (N2004). The evaluation
  runs the extensions' judgements before money, then money, then core's rules
  (each as declared), then the mail step, which queues the confirmed mail for
  every `confirmed` record the pass wrote
  (`Mail\Api\ActionMails::due()`, keyed by the record). A core rule reads its
  own kind and earlier core kinds; an extension rule its own and every core
  kind, never another extension's. A money settings apply's re-evaluation
  carries `DecisionInput::$settingsApplied`, the one time a rule may judge
  again when the deadline it judged changed.
- The decision rule contract (`DecisionRule`, `DecisionInput`, `Decision`,
  `Transition`) is `Api`; the registry `DecisionRules` is not. Foundation's
  boot adds core's rules (Pricing's confirmation, over the materializer's own
  composition), publishes the registry and, once the extensions have
  contributed, adds their `Contributions::decisionRule()`s as extension rules;
  the periodic run gets the contributed `timeRule()`s the same way. The time
  rule contract (`TimeRule`, `TimeRuleInput`) is `Api` too.
- The runner evaluates each touched registration once, at the outermost use
  case, after `execute` and before the audit entry; a rule failure rolls back
  the whole use case.
- Only `FlagEvaluationFailure`, run by `Api\Evaluation\Evaluations` (for the
  periodic run and a money settings apply) in a transaction of its own, inserts or replaces a row of `kalaka_evaluation_failures`; every
  successful evaluation of the registration, interactive or periodic, deletes
  its row. A repeat of the same failure (same rule, same error) does not run
  it again, so the row keeps when it first failed. The periodic run retries
  flagged registrations once an hour, and on every run an admin or WP-CLI
  starts. `Api\Evaluation\EvaluationFailures::ruleOf()` is the plain read of one
  registration's flag, for a screen that shows it.
- The periodic run runs only while `LoadState` is open and only under its lock;
  it sweeps only published events, evaluates each registration in its own
  transaction through `PeriodicEvaluation`, and writes its last-run time only
  after a completed run. Its WP-Cron handler lets no exception escape: it logs
  and returns.
- A time rule that throws is isolated to its rule and event: the run logs it
  through the error-log writer, counts it and goes on. Its window is kept in
  `kalaka_periodic_run_missed` until the rule succeeds for that event, or
  until the event is no longer published or the rule no longer registered.
- A retryable failure while evaluating a registration sets no "evaluation
  failed" flag: `PeriodicEvaluation` returns null, the run counts the
  registration as skipped and keeps its windows for the next run.
- The periodic run ends with the contributed `PeriodicStep`s, in contribution
  order, each behind `Boundary::background()`: one that throws is logged
  unless a run recorded it, and the next step and the last-run write go on.
  The steps run even when the sweep or the flag retries throw; that run then
  ends without its last-run time.
- An act's retry key is `Api\ActKeys`: `recall()` inside the transaction with the
  registration locked, then `remember()` with the result; a key held with other
  input is an `IdempotencyConflict` (409), a preview and a null key neither
  recall nor store. Only `ActKeyRepository` writes `kalaka_act_keys`, append-only,
  one registration's key each. The ledger's manual entries keep their own key.
- A once-only insert uses `insertUnlessDuplicate()` (`INSERT IGNORE`): a taken
  unique key writes nothing, audits nothing and is no error; it is never
  retried.
- `NamedLock` is for work outside any use case that must not overlap with
  itself; its name is scoped to the site's database and table prefix, and it
  is taken without waiting unless the caller asks to wait, in seconds (the
  card payment start does, up to ten). [UNAPPROVED N2010, N2011] [R610]
- WP-Cron timestamps come from the `Clock`, never `time()`; the upgrader lock's
  own stamp is WordPress's and is not ours to set.
- The periodic run's stall warning (a `SiteWarning` with a Site Health test)
  only reads `kalaka_periodic_run_last`, `kalaka_periodic_run_failure`, the
  `Clock`, `BinlogCheck` and the request's `LoadState`; it writes nothing and never schedules, starts or
  unlocks a run.
- The database health check (`IsolationHealth`) only reads `BinlogCheck`; it
  writes nothing.
- Standing conditions are `Api\SiteWarning`s: a check writes nothing, is
  cheap, never throws and runs through the boundary; Site Health is used only
  for environment requirements; the boot registers the banners before any
  module. A warning whose cause is another warning's condition stays
  silent.

# Mail

Mail is mails, deliveries and the sender
([Core modules](../../../../docs/architecture/modules-and-extensions.md#core-modules)).
So far: the delivery queue, the sender, pausing, the mail counts, the mail
bodies, the renderer, the per-event action-mail catalogue and the manual mail.

## Sections it implements

- mail.md: [Words](../../../../docs/architecture/mail.md#words) (deliveries),
  the queue of [Five kinds of mail](../../../../docs/architecture/mail.md#five-kinds-of-mail),
  [Sending](../../../../docs/architecture/mail.md#sending),
  [Failures](../../../../docs/architecture/mail.md#failures),
  [Pausing](../../../../docs/architecture/mail.md#pausing),
  the action mails of [Configuration](../../../../docs/architecture/mail.md#configuration),
  [Content](../../../../docs/architecture/mail.md#content), and the Manual row
  of [Five kinds of mail](../../../../docs/architecture/mail.md#five-kinds-of-mail).
- foundation.md: the mail line of [Failures](../../../../docs/architecture/foundation.md#failures),
  the two mail warnings of [Site warnings](../../../../docs/architecture/foundation.md#site-warnings),
  the mail part of [Deferred work](../../../../docs/architecture/foundation.md#deferred-work).

## Invariants

- Deciding that a mail is due inserts a pending delivery through
  `Api\MailQueue::add()` inside the deciding use case; the key (event, mail,
  registration, cause) makes it once-only, and a repeat inserts nothing and is
  no error (`INSERT IGNORE`).
- Nothing reads `kalaka_deliveries` but the sender (`DeliveryQuery`), the
  counts of `Api\MailStats`, the staff listing of `wp kalaka mail failed`
  and of the screen's troubled list (`DeliveryQuery::troubled()`, the same
  query, through `Api\Deliveries::troubled()`: the registration code, never the
  address or a name), and the payment reminder's step and its warning's count
  (`Reminder\ReminderPending` through `DeliveryRepository::reminderCauses()`,
  the pairs already queued); no decision, condition or view depends on it.
- `wp_mail` is called only by `Sender`, which runs from the nudge hook
  `kalaka_send_mail`, from itself and as the periodic run's step, never in an
  interactive request, and only under the named lock `mail_sender`.
- The sender does not run without a bound `MailComposer`: deliveries stay
  pending. The module binds `Body\KindComposer`, which composes a manual
  delivery from its send batch (`Body\ManualMailComposer`) and every other as
  an action mail (`Body\ActionMailComposer`).
- A mail body is a `kalaka_mail` post of one event (`kalaka_event_id`),
  edited in the block editor by full access, by the event's
  `kalaka_edit_mail_templates` action for a template no point uses and by its
  `kalaka_edit_action_mails` action for one a point uses (`Api\MailAccess`:
  the per-post capabilities, the five actions declared beside
  `kalaka_manual_mail`, the map_meta_cap/user_has_cap filters, and the
  overview/view split of the page; a grantee's save is kses-filtered as for a
  user without `unfiltered_html`); its blocks are content and
  the condition blocks, never a field block or a form-only block (refused
  at save, `field_in_document`, `form_block_in_document`). An event's layout is raw HTML
  with `{{content}}` exactly once and otherwise only typed `{{key}}` placeholders of the values
  present in every mail's context (`MailValues::layoutTypes()`: `recipient.*`,
  `registration.*`, `event.*`, `time.now` included; the participant fields,
  `payment.*`, `page_<ID>.link` and `reminder.days_before` stay body-only), any
  other typed placeholder refused at save (exactly `{{content}}` until set) [UNAPPROVED R641],
  stored verbatim (full access is trusted
  like `unfiltered_html`) and never escaped. Inline value spans, bindings and chains are not read in
  the layout and stay verbatim, inert. The per-event settings and the
  layout live in Mail's tables (`kalaka_action_mails`, `kalaka_mail_layouts`),
  never in post meta, with one exception: whether the layout (the levélkeret)
  wraps a mail is a property of its template, the post meta `kalaka_uses_frame`
  (`MailPosts::usesFrame()`, true until set, the template's editor writes it
  per D4/D6), read by
  `MailRenderer::renderBody()` for an action mail and a manual mail alike; no
  action mail setting and no manual send carries it. A body serves one action mail only (mail.md, "Words":
  `UpdateActionMail` refuses another mail's body, and `body_id` is unique).
  Any body of the event may be assigned, a draft included, and a point
  switched off may keep one that is no longer published; only a published body
  lets the point send, and switching a point on with a draft is refused
  (`PointTemplateUnpublished`, `kalaka_point_template_unpublished`). Assigning
  or swapping a point's template switches the point off; saving the template
  itself changes no point. A point's "new template" (`Api\MailTemplates`,
  `POST …/events/{id}/mail/points/{mail}/template`) makes an empty draft of the
  event, assigns it to the point and so switches the point off; an assignment
  the use case refuses removes the post again.
  `POST …/events/{id}/mail/templates` makes one with no point
  (`MailTemplates::createDraft()`): the screen's unassigned templates, no point
  changed and nothing switched off. A body a switched-on
  action mail uses is neither trashed nor deleted, never leaves `publish` and
  never changes its event (`Body\BodyInUse`, on every path; REST refuses with
  `kalaka_mail_in_use`).
  A mail's version is the latest
  non-autosave revision ID; revisions of mail documents are never pruned.
- An action mail is decided only through `Api\ActionMails::due()` inside the
  acting use case, or inside the evaluation that use case runs (confirmed),
  which queues it only when the event has it switched on and
  looks at nothing else (not the event's state), except the one hold: while the
  registration is `waitlisted` (inactive), `due()` queues only the waitlist
  mail, for every other action mail, whoever asks; the status is read from the
  registration there, once. The admission mail ("registered") is decided after
  the status is `registered`, so it passes. A held mail is not queued later.
  `ActionMails::isOn()` is the
  plain read of that switch, for a preview that queues nothing.
- The payment reminder (issue #306, D1–D14) is no action mail: the periodic
  run's `Reminder\ReminderStep`, beside the sender, decides it — for each
  published event whose point is on, `Reminder\ReminderPending` (the one read
  the step and the „Azonnali kiküldés” warning's count share) names each
  unconfirmed `registered` registration whose deadline is ahead
  (`Registrations::paymentDueBetween()`, the window to `now + max days + 2`)
  with its latest passed row, leaving out pairs already queued, and one
  `Reminder\QueueReminders` use case per event with something pending inserts
  them in one transaction (kind `reminder`, cause the registration with key
  `d<days>t<HHMM>`); an idle run runs no use case and writes nothing, and a
  failed run queues nothing, so the next run sends what is still due. A row's
  moment counts calendar days from the shown deadline day (the end instant of
  `Event::paymentDue()` minus one day in the site time zone, at the row's
  time), never re-derived. The moments live in `kalaka_reminders`
  (`Reminder\ReminderRepository`, the only writer; `Reminder\SetReminderMoments`
  saves them, judged by D11's refusals, in sending order; no row is one row,
  3 days at 08:00). The template takes the registration mails' keys and
  `reminder.days_before` (the row's day count, a number with its text), declared
  for this point only (`MailValues::types(..., reminder:)`, `BodyCheck` by the
  body's assignment) and none in every other mail; the composer reads the count
  from the delivery's cause key. Body in use, one template per point and the
  published-only switch-on hold for this point as for the action mails.
- The "payment recorded" mail is decided by `Api\ActionMails::lineRecorded()` in the use case that recorded the
  line: the participant's money in and out, a payment or a refund, by hand or online, and nothing for a
  correction, a charge itself, a replay or another payer's line (which lines: `Api\PaymentRecordedLines::announces()`, the one rule, which the mail's read of the line through `Portal\Api\MailMoney` uses too); its cause is the ledger line (`ledger_line`, the line's ID), and the mail reads that line at send time
  as the keys `payment.amount`, `payment.direction`, `payment.method` and `payment.date`, which every mail
  declares and none but this one fills (`MailRenderer` hands the line to no other mail).
- A mail body places the money table and the transfer block as the blocks `kalaka/mail-money` and
  `kalaka/mail-transfer` (`Body\MailBlocks`). They render the registration whose mail is rendering
  (`Body\MailInProgress`), through `Portal\Api\MailMoney` (the status page's own read), in mail markup, and nothing
  outside a mail's render, and none for a waitlisted registration, as its page shows none. The mail reads its
  own rule, `RegistrationStatusView::showsMoneyInMail()`: unchanged by #419, it still renders the money table
  while a request awaits an answer, although the status page shows none then (owner ruling 2026-12-16, #419) —
  whether the block is placed is the template's choice; the transfer block is empty while awaiting, as no
  transfer details are read then. Only a mail body's
  editor offers them (`Module::OWN_BLOCKS`, the mail `BlockHost`'s `hostOnly`). A mail is HTML only:
  no plain-text twin.
- The payment deadline is the mail value `registration.payment_due`: a date, the due day the status page shows
  (the end of `PaymentView::paymentDue` minus one day in the site time zone), or none wherever the page shows
  no deadline line (no payment-due N, a request awaiting an answer, nothing due, a withdrawn or removed
  registration with a fee still due, a waitlisted registration, a closed event, or a confirmed registration on an
  event with a deposit). It is the page's one rule,
  `RegistrationStatusView::paymentDeadlineDay()`, read through `Portal\Api\MailMoney` at send time, never
  re-derived in Mail, and read only for a body or its layout that mentions the key (an inline value or a
  condition), so a mail that never reads it costs no status read. [UNAPPROVED N1800, R641]
- The amount still needed is the mail value `registration.amount_needed`: a number with its money text
  (`MoneyText`), the missing deposit on an event with a deposit and otherwise the participant's balance rounded up
  to the payable unit, or none wherever the page offers nothing (not `registered`, confirmed, an answer awaited, a
  closed event, nothing to pay). It is the page's own read, `Portal\Api\MailMoney::amountNeeded()`, and read only
  for a body or its layout that mentions it, like the deadline. [UNAPPROVED R641]
- Whether the registration is paid in full is the mail value `registration.paid_in_full`:
  a choice of `yes` or `no` with no display text, like `registration.from_waitlist`,
  for a condition (the "payment recorded" mail's optional part). It is the status page's own last money row
  across every payer's table (`Portal\Api\MailMoney::paidInFull()`: the participant's `ParticipantMoney` and
  each `OtherPayerMoney`, `due` positive means `Még fizetendő`, `due` null means overpaid, zero means settled;
  below one fillér counts as zero through `MoneyRead`/`countsAsZero()`), never the emptiness of
  `registration.amount_needed`: that is also none once the registration is confirmed, so a deposit alone on an
  event where the deposit confirms would read as paid in full. It looks at every payer of the registration,
  not the participant's alone, so a congregation share still owed reads `no`. It is none
  wherever the mail's rule shows no money table (`RegistrationStatusView::showsMoneyInMail()`: a waitlisted registration, a
  closed or archived event, no view), and it still reads yes/no while a request awaits an answer, although
  the status page shows no money table then (owner ruling 2026-12-16, #419); a withdrawn or removed registration on an open event
  keeps its tables on the page and reads `yes`/`no` from them. A registration with no charges at all has a
  zero `due` everywhere and reads `yes`. Like the deadline and the amount needed, it is
  read only for a body or its layout that mentions the key (an inline value or a condition), so a mail that
  never reads it costs no status read. [UNAPPROVED R641]
- The same two blocks typed by hand: a paragraph or an HTML block that holds only `{{money_table}}` or
  `{{transfer_details}}` is the matching block (`Body\MailBlocks::expand()`, at any depth, in a condition's branch
  too). Both readers of a body, `Body\BodyCheck` and `Body\MailRenderer`, read the body through it; the stored body
  stays as typed. The two keys are not values of the mail's context (`MailValues::types()` does not declare them), so
  placed anywhere else (inline in a text, in an attribute, in a binding or a condition) they are unknown placeholders:
  refused at save and a failed mail at send (`BodyUnusable`), never dropped. No second renderer: the typed key and the
  block render through `MailBlocks` and `MailMoney`.
- A mail is rendered at send time by `Body\MailRenderer`, through
  `Forms\Api\Values::render()` with the mail's context and no evaluator of
  its own; the rendered body is put back in place of the layout's `{{content}}`
  without being rendered again, and the layout's own typed `{{key}}` placeholders
  are filled by `Forms\Api\Values::fillPlaceholders()` in its two parts around
  `{{content}}` with the same context, after checking the whole layout against
  the layout's allowed keys (`MailValues::layoutTypes()`, `Values::unknownPlaceholders()`),
  so a layout key gone stale fails the delivery as an invalid layout does. The layout is never
  rendered as a document: spans, bindings and chains in it stay verbatim. [UNAPPROVED R641]
- No mail key makes a set-password link (owner ruling 2026-12-14, R620):
  `account.password_link` and `account.unverified` are gone, and Kaláka never
  creates a password reset key. A template stored before the change still
  loads and saves; rendering it fails as for any unknown key (R626).
- Every registration mail goes in one `wp_mail` call to the contact address
  and the owner account's current `user_email`, when the registration has an
  owner account that still exists (owner ruling 2026-12-14, R621):
  `MailValues::recipients()` (contact first). Addresses equal ignoring case
  appear once; a missing or `is_email`-invalid address is left out, and the
  delivery fails as `invalid_address` only when none is valid. The mail's
  content is unchanged: `recipient.email` stays the contact address.
  `Api\MailRecipients::of()` stays the contact address alone.
- `MailComposer::recipient()` returns those addresses and throws only
  `RecipientUnavailable` when they cannot be determined (no
  registration: `no_registration`; slot form unpublished, or the version the
  registration was submitted with broken: `no_recipient_form`); the sender
  fails the delivery with that reason, with no attempt and no count toward
  pausing. The recipient and the display name are the marked fields of that
  submitted version, never the current one.
- The sender composes before the claim. `compose()` throws `BodyUnusable`
  when the body cannot render for its own reason: none assigned (`no_body`),
  gone (`missing`), unpublished (`unpublished`) or of another event
  (`other_event`), or, by `Values::check()` against `MailValues::types()` (and `paths()`), an
  undeclared key (a typed placeholder included: `unknown_placeholder {{key}}`), an invalid condition, a misplaced branch; the delivery is failed with `body <problem>`, no attempt and no
  count toward pausing. Any other throw is an error, recorded after the claim.
- A body saved as published or scheduled is checked first (`Body\BodyCheck`):
  a placeholder typed as `{{key}}` whose key the mail's context does not declare
  (`{{content}}` always) is refused before anything else, with every such key
  as typed (`Forms\Api\UnknownPlaceholder`, `kalaka_unknown_placeholder`, 422 on
  REST; the same text as the notice, the log line and the command line's
  refusal); any other problem is refused by REST with 400 `kalaka_mail_body`; any other path vetoes it
  gracefully (a published body keeps its content, another stays unpublished),
  tells the saving user in an admin notice, writes a log line and, on
  WP-CLI, warns and fails the command.
- The catalogue lists every `ActionMail` case, whether or not an act on this
  line queues it yet; `ActionMail::isWired()` is the one declared list of the
  points that work, the list the screen shows (a point that is not wired can be
  set up and switched on, but nothing sends it), and the PR that adds a producer
  keeps it current. [UNAPPROVED R334] It has five action mails; "answered",
  keyed by the answer record of Registrations' answer act, is the fifth, and a
  body may branch on `registration.awaits_answer`, a yes/no choice with no
  display text. The mail context takes `registration.code`,
  `registration.status` (with its word) and `registration.awaits_answer` from
  the one source, `Registrations::factsOf()`, and adds only the mail's own keys.
  Admission from the waitlist sends "registered", and a body tells it apart
  with `registration.from_waitlist` (`yes` while the registration's `registered_by` is
  `admission`).
  A stored row whose key is no longer an action (the former `admitted`) is
  skipped and logged on read; no schema change removes it. A point's key is not
  only an `ActionMail`: the payment reminder's row carries `payment_reminder`
  (`Api\PaymentReminder`, not an `ActionMail` case), and the catalogue read
  (`ActionMailSettings`, `ActionMailSetting`, `EventMailSettings`,
  `ActionMailRepository::ofEvent()`) admits it, last in the list, with the same
  switch, template and levélkeret controls; `UpdateActionMail`'s input accepts
  its key.
- No Mail use case reads WordPress data in its transaction. `UpdateActionMail`
  gets the body's facts (`Catalogue\MailBody`: its event, whether it is
  published) read before the
  run by `UpdateActionMail::prepared()`, which the ability's `$prepare` and
  the entry `Api\ActionMailSettings::update()` both call;
  run without them it refuses a body assignment or a switch-on. It does not
  check the keys: a body is checked at its save, and one that goes stale
  later fails per delivery without pausing. What a change leaves an action
  mail as is judged by one check, `UpdateActionMail::refuse()`, which `execute()`
  runs and the event's mail read runs on a copy of the entry switched on and
  off (`can`, `refusals`, and `enable_unavailable`, the read's word for
  `switch_on`'s refusal), so no copy of the rule exists. The refusals with a
  meaning of their own are typed (`MailNeedsBody`, `BodyTaken`,
  `PointTemplateUnpublished`,
  `LayoutPlaceholderCount`, `LayoutOtherPlaceholder`, each with its own code and
  the approved text).
- The secret link reaches a mail only as the value `registration.link` (on the
  event's status page, `Events\Api\Event::statusPageUrl()`: the slot's
  permalink, else `home_url('/')`) or a page-link value `page_<ID>.link`, both
  from `Registrations\Api\SecretLinks::url()`
  (the second on the published page with that ID: following it makes the
  registration active there, which signing in alone does not). `page_<ID>.link`
  is declared only for a page the body places and that is published now, and
  made only for a body that places it; a page unpublished or deleted after the
  mail was queued is an undeclared key, `BodyUnusable`. The link is never stored
  on a delivery, logged or audited; render failures name a problem code and a
  key, never a value.
- Before each claim the sender reads the pause fresh (`Pause\MailStateQuery`,
  past every cache) and checks each address with `is_email()`; a missing or
  invalid address is left out, and only no valid address at all marks the
  delivery failed with no attempt.
- A delivery is claimed (`ClaimDelivery`) before `wp_mail` and recorded
  (`RecordDelivery`) after it, each in its own committed use case run as the
  system. On an error it goes back to pending with its error and the run stops;
  the next run tries it first; two errors in a row pause sending. Only a
  successful attempt resets the errors in a row.
- A stored error is the reported text as it is (`DeliveryError`): on the
  delivery, on the pause, in the audit diff and in the banner; the error log
  gets the same failure under the same correlation ID.
- The pause lives in `kalaka_mail_states` (one row), written only by
  `PauseMail`, `ResumeMail`, `SetMailBudget` and `RecordDelivery`; only a person resumes. The
  warnings read it, never the deliveries table.
  [UNAPPROVED R340] The hourly budget is also a WordPress setting that WordPress does not store
  (`Pause\BudgetSetting`, group `kalaka_mail`, option `kalaka_mail_hourly_budget`): a screen saves it through
  `options.php`, `get_option()` answers from the state row, the sanitize step runs `SetMailBudget` as the
  saving user (a refusal is a settings error with the use case's text), `pre_update_option` hands back the old
  value so a save through it writes no option row (the filters exist on the admin side only), and the group's
  capability is full access.
- The Mail use cases are site-level (only the system, WP-CLI and full access
  run them), except three event use cases a grant can carry:
  `kalaka/send-manual-mail`, carried by `kalaka_manual_mail`
  (`Api\ManualMails::GRANT_ACTION`) for the registrations its `selection` names,
  which must all be inside the grant's view (listed codes, or the rows of a view the holder holds that the grid's
  filters and search leave); and `kalaka/update-action-mail` and
  `kalaka/set-reminder-moments`, carried by `kalaka_edit_action_mails`
  (`Api\MailAccess::EDIT_ACTION_MAILS`).
- A manual mail is one send batch (`Manual\MailBatch`, `kalaka_mail_batches`)
  and its members (`kalaka_mail_batch_members`: a code and an outcome, queued
  or skipped because it is not registered (withdrawn, removed or waitlisted); never an address, a name or rendered
  content). The batch is the cause of each of its deliveries (`mail` =
  `manual`, kind `manual`, cause `mail_batch` and the batch ID), so a
  registration gets a batch's mail once. `SendManualMail` only inserts the
  batch, the members and the pending deliveries, in one transaction, and
  writes no registration and runs no evaluation; it reads no WordPress data in
  its transaction (the body's facts, and the codes of a view selection, come from
  `SendManualMail::prepared()`, which the ability's `$prepare` and `Api\ManualMails::send()` both call). The
  input's `selection` is `{codes}` (at least one, each once, no maximum) or `{view, grant, filters?, search?}`:
  every row of the held view that the grid's filters and search leave, across all pages, resolved to codes by
  `Admin\Api\GridSelection` (the grid's own held view, `Access::viewOf()`, and `ViewQuery::codesOf()`, so a
  hidden row is never reached and a bad filter is the grid's own refusal), read again at every send, so it
  follows the data; the access check then runs on the resolved codes, and a selection that matches nothing is
  refused. The result
  carries the caller's warnings, `paused` and `held`, on every path: a grant
  holder cannot read the sender's state, so this is where they learn the mail waits. The
  optional `request_key` makes a repeat in the same event return the first
  batch and queue nothing: a view selection repeats on the same key, body and sender whatever the view
  resolves to now, and the same key for another body, another sender or other codes (a listed selection's)
  is refused. A send's plan (which codes queue, which are skipped and why, which
  are no registration of the event) is the one `SendManualMail::plan()`, which
  the use case runs and the command line's preview shows; a code that is no
  registration of the event refuses the batch (`UnknownRegistrationCode`). Any
  published body of the event may be sent, an action mail's included. A
  paused site or an unpublished event still queues: the deliveries wait. The
  batch's own record is read through `Manual\MailBatchQuery`, never through the
  deliveries.
- A manual delivery is composed from its batch at send time
  (`Body\ManualMailComposer`, through `MailRenderer::renderBody()`); a batch
  that is gone is `BodyUnusable` (`no_batch <id>`), failed with no attempt and
  never counted toward pausing.
- `wp kalaka mail send|batches` (`Cli/ManualMailCommand`, `Cli/ManualMailBatchesCommand`) is a thin entry
  point beside `MailCommand`: `send` shows what it would do through the checked
  preview, `Api\ManualMails::preview()`, which checks the actor's grants on the
  codes (`AdminAccess::check()`) before it prints anything about them, asks first
  (`--yes` skips; `--dry-run` only shows) and changes only
  through `SendManualMail`, whose `refuseUnknown()` it runs ahead of the question;
  `batches` reads the batch's own record for full access only.
- `wp kalaka action-mail list|show|on|off|body|layout <event_id> …` (`Cli/`) is a
  thin entry point: it changes only through `UpdateActionMail` and
  `SetEventMailLayout`, as the command line or as WP-CLI's `--user`, and prints
  the use case's own refusal; `list` and `show` read for full access only. `body`
  is the one write outside a use case: the `kalaka_mail` post, saved published
  under the editor's check (`BodyCheck::refusal()`, the one function the editor's
  filters call too, checked ahead so its text is printed) and only after the
  actor passed the use case's access check; it assigns a first body through
  `UpdateActionMail` and never switches a mail on. `list`, `show`, `body` and `layout` share
  `Cli\CliInput` (event ID, format, the read guard, which runs before an event is looked up) and
  `CliActor::current()`; so do `mail status`, `failed` and `batches` below.
- `wp kalaka mail status|pause|resume|budget|clear-queue|clear-event|failed` (`Cli/MailCommand`) is a
  thin entry point: it changes only through `PauseMail`, `ResumeMail`, `SetMailBudget`, `ClearMailQueue` and
  `ClearEventMail`, as the command line or as WP-CLI's `--user`; `status` and `failed` read for
  full access only. Only a person resumes: `ResumeMail` refuses any actor that is no person
  (`ResumeNeedsPerson`), and `resume` adds the hint to give `--user`. The clears ask first
  (`--yes` skips), after the access check; `clear-event` runs the use case's own `ClearEventMail::refuse()`
  ahead of the question. Whether an event's mail is held is read once, in `Api\MailHold`, by the sender,
  the clear and, from #244, the manual send's warning.
- The nine use cases `kalaka/update-action-mail`, `kalaka/set-event-mail-layout`,
  `kalaka/pause-mail`, `kalaka/resume-mail`, `kalaka/set-mail-budget`, `kalaka/clear-mail-queue`,
  `kalaka/clear-event-mail`, `kalaka/send-manual-mail` and `kalaka/set-reminder-moments`
  are abilities, registered
  in `Module::boot()`; each is the one entry a screen and the command line share,
  and only the two that read WordPress data first have a `$prepare`
  (`prepared()`). `kalaka/queue-payment-reminders` is no ability: only the
  periodic step runs it, as the system. The screens' reads are `Rest\MailRoutes` under
  `kalaka-admin/v1`: delivery only, with every rule the use case's or an `Api`
  read's own. The site-wide sender read is for full access; an event read or write is gated by the event
  right it serves (`Api\MailAccess`: overview for the troubled list and batches, template edit for a new
  unassigned template, action-mail edit for a point's new template and the reminder preview, any mail
  section for the filtered event read), except the manual mail's preview: its gate
  is `Access::mayReachAdmin()` and `Api\ManualMails::preview()` runs
  `AdminAccess::check()` before the plan, so an unknown code and a code outside the
  view give the same refusal, and the event's existence is looked for after it. The preview takes the same
  `selection` and returns `count`, the number of codes it resolves now, beside the plan.
  The failed list and the batch's members show each registration's code and its
  display name (resolved through `Admin\Api\ViewQuery::namesOf()` on the viewer's
  held view, so a viewer without name access sees the code only), never an
  address; the preview carries the same name in its `names` map.
- Every stored instant goes through `Instant`; the current time comes from the
  runner's `Clock`. The one other duration is `Stopwatch`'s wall time, which
  caps a run at 20 seconds.

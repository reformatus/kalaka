# Aid

Aid is adjudicated financial aid (the organizations call it a scholarship):
one feature plugin, `kalaka-aid` (module `aid`), an extension that uses only
core's public API
([Packaging](../../../../docs/architecture/modules-and-extensions.md#packaging)).
The participant states what they can pay, staff or a partner decide whether
and how much to grant through the one "answer a request" act, and no payment
is asked until decided. Sponsor and church support is the other extension
(`kalaka-support`).

## Sections it implements

- money.md: the aid of [Core money scope](../../../../docs/architecture/money.md#core-money-scope)
  (the request, the award as a participant field of source "extension", only
  the participant's own part),
  the aid stage of [Materializer](../../../../docs/architecture/money.md#materializer),
  [Money settings apply](../../../../docs/architecture/money.md#money-settings-apply).
- foundation.md: [Facts, decisions and computed values](../../../../docs/architecture/foundation.md#facts-decisions-and-computed-values)
  (an answer is a fact; "awaits an answer" is computed, never stored).
- events-and-forms.md: [Fields](../../../../docs/architecture/events-and-forms.md#fields)
  (the declared `extension` fields `aid_can_pay` and `aid_award`).
- modules-and-extensions.md:
  [The extension surface](../../../../docs/architecture/modules-and-extensions.md#the-extension-surface)
  (the fee-component and request-source points),
  [Identifiers](../../../../docs/architecture/modules-and-extensions.md#identifiers),
  [Schema ownership](../../../../docs/architecture/modules-and-extensions.md#schema-ownership).

## Invariants

- The plugin uses core only through `Kalaka\<Module>\Api\…` (deptrac); core
  never uses the plugin.
- An event has aid when it has a row in `kalaka_aid_settings` (the label the
  organizers give it); only this module writes the table, `AidSettingsRepository`
  being its only writer. Aid changes only through `kalaka/set-aid`, the save
  step of a money settings apply (`Api\Aid::propose()` with
  `Pricing\Api\MoneySettings`): preview, then apply. Turning aid off is
  refused (`Api\AidInUse`, code `kalaka_aid_in_use`, by `propose()` and `SetAid`, through `AidUse`) while an open
  registration has a request awaiting an answer or holds an award above zero; otherwise it deletes the row only:
  the stored refusals (award 0) stay and the component writes no line for an event without aid. Turning aid on
  again revives the stored answers.
- The save declares two participant fields of source `extension` (number
  fields) as declarer `aid` (the module's ID, `SetAid::DECLARER`), money relevant: `aid_can_pay`, form-writable, where the participant states what they can pay, and
  `aid_award`, never form-writable. A form links to `aid_can_pay` by key; who
  sees it is a condition on the form. Their keys are judged by core's
  `ParticipantFields::checkDeclarable()` (a form's number field is adopted; a
  staff or system field, another type or another declarer's field refuses
  with `RuleViolation`), never by a check of this module.
- An aid request, `aid`, exists while the registration holds a value in
  `aid_can_pay` or in `aid_award` and the event has aid. Staff answer 0 when nothing is
  needed. The request source reads only the field values and the settings.
  `awaitingRule()` is the same question as a declarative `AwaitingRule` for the admin grid's awaiting column (core
  compiles it to SQL; the source writes none): `aid_can_pay` holds a value and `aid_award` none (any award, `0` included, is an answer); null while the event has no aid.
- The award is written only by `AidRequests::writeAnswer()`, called by the
  answer act: the amount for a yes (above zero, and no more than the number
  field holds), 0 for a no, under the declarer `aid`. The answer act refuses a yes above the full price, the part
  the component caps at, from this source's `terms()` (`AidRequests::terms()`: `RequestTerms` of the part after
  the tier, support and share stages, from `ComposedFee::totalBefore()`, and `aid_can_pay`; null without aid or
  when the registration is not `registered`). The award field
  is the truth of the answer (`isAnswered()`): empty is awaiting, `0` is
  refused, an amount is granted. An emptied `aid_can_pay` leaves the request
  and the award's line, so staff can still change the award. Nothing else
  sets `aid_award`; nobody sets a derived fact directly.
- The fee component `aid` composes at the aid stage, returns a value and
  writes nothing. The award is one participant-side item line `aid:award`,
  capped at what the participant owes after the tier, support and share
  stages and before the extras; the component's cap stays for a part that falls after the answer. No award, or
  an award of 0, writes no line; an unanswered request has no award, so in a real composition it reduces
  nothing. Only a draft composed as if granted (`FeeComponentInput::$draft` with `$assumeGranted`) composes a
  pending request as if granted for the amount asked for — the participant's part before the aid stage less
  `aid_can_pay` — so the price preview shows the line and the total as if granted; an asked amount of zero (or
  below) writes no line. It never reads a charge line.
- Aid reduces only the participant's part, never the congregation's share.
- The aid line is named by the event's aid label (`NamedFeeComponent`); the label
  is never „Kedvezmény” (any case, trimmed): `propose()` and `SetAid` refuse it.
- No UI. Its Hungarian texts are the plugin name and the titles of the two
  fields (`SetAid`); the organizers' label of the aid is their own setting.

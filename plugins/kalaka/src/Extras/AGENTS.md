# Extras

Extras is extra charges and the donation: a core module (`extras`), not a
plugin. It holds two fee components at the extras stage and is core money
([Money](../../../../docs/architecture/money.md#core-money-scope)).

## Sections it implements

- money.md: extra charges and the donation of
  [Core money scope](../../../../docs/architecture/money.md#core-money-scope),
  [Money settings apply](../../../../docs/architecture/money.md#money-settings-apply)
  (no tariff snapshot), the extras stage of
  [Materializer](../../../../docs/architecture/money.md#materializer), and the
  extra charges [Congregation share](../../../../docs/architecture/money.md#congregation-share)
  may cover (those marked `shareable`).
- events-and-forms.md: [Fields](../../../../docs/architecture/events-and-forms.md#fields):
  who defines a participant field (code declares what it acts on; a form field
  joins by key) and the number field (Forms' type, whose settings the
  participant field keeps).
- modules-and-extensions.md:
  [Core modules](../../../../docs/architecture/modules-and-extensions.md#core-modules),
  [Schema ownership](../../../../docs/architecture/modules-and-extensions.md#schema-ownership),
  [Identifiers](../../../../docs/architecture/modules-and-extensions.md#identifiers).

## Invariants

- A contributed `Api\ExtraChargeCaller` (`Contributions::extraChargeCaller()`)
  is a second caller of an extra charge: Extras registers it as its own fee
  component under the caller's id (`Api\ExtraChargeComponent`), so its line is
  `<caller id>:<charge key>` with the charge's amount, label, payer and
  `shareable` rule, and the blocked check follows that id. A charge is counted
  once: a form field that calls it wins (the line stays `extras:<key>`) and
  the caller adds nothing (`CallerCharges`) — a fallback only, since no form of
  the event may hold a field for a pointed charge (Forms closes it). A caller with settings, an
  `Api\ExtraChargeSettings`, carries them as a `ConfigurableFeeComponent`
  through the money settings file. `ChargeRemovalGuard` refuses taking out a
  charge a caller points at. A caller cannot point at a charge with a payer
  question, and the charges' save cannot give a payer question to a pointed
  charge: both saves refuse (`ChargesInput`; the late fee's own input).
- Its fee components `extras` and `donation` compose at the extras stage,
  return a value and write nothing. Each reads its settings as they are now:
  there is no tariff snapshot. Each charge is the line of the one fixed `payer`
  it names (the participant unless set), or of the payer its payer question's
  answer names; a called charge with no payer answer, or none of its options,
  owes nothing on nobody, with no warning; the donation stays the participant's.
  Support composes earlier and never covers them. The congregation share
  composes earlier too and takes into its base what the registration owes for
  the charges marked `shareable` (such a charge is the participant's, and its
  line stays theirs): the component publishes that amount by the same rule as
  its lines, through `Pricing\Api\OwesShareable::shareableOwed()` and the plain
  read `Api\Extras::shareableOwed()`.
- Extras **defines** the participant fields it acts on
  ([Fields](../../../../docs/architecture/events-and-forms.md#fields)): each
  charge declares a field with the charge's key, as `extension` source,
  form-writable, titled with the charge's label (`ParticipantFields\Api\ParticipantFields::declareExtensionField()`
  in `SetExtraCharges`), and so does the donation's `adomany` (a number
  field, titled `Adomány`) on every save, with or without
  charges. A charge with a payer question declares that choice field beside
  its own, in the same save: the question's key, its label as the title, its
  options (value and label), `extension` source, form-writable and money
  relevant; a form field joining it offers only the declared options, as
  every `extension` choice field's does. The type is the charge's setting `type`, `consent`
  when absent or `number`; the document's `show` reads it
  back from the declared field. A form field joins the field by taking its
  key and never creates it. A `form` field of the same type that holds the key
  is adopted (it becomes the declared `extension` field, retired or not, its values untouched);
  a key a `staff` or `system` field holds, or a field of another type, refuses the save, whole and early
  (`ChargeField` at the preview, the declaration at the save; the CLI prints its own English line). A number
  charge's field fixes its decimals at 0, and a form field that joins it holds none
  (`SharedKeyCheck`'s `extension_decimals`). Every declaration stores
  `extras` (its module's ID) as the field's declarer (`declared_by`) and marks it money relevant (locked after its first
  write; `adomany` too), and a key another declarer's `extension` field holds is refused, by the
  one check `ParticipantFields::checkDeclarable()` (`ChargeField` calls it). A charge taken out
  leaves its declared field in place, as every kind of item does, but a charge an open (`registered` or
  `waitlisted`) registration chose is not taken out: the preview and the save refuse it (`ChargeRemovalGuard`, through
  `Registrations::openChose()`: a consent's `1` or a quantity of one or more; the save takes the event row
  first, as a submit does, before it reads) [UNAPPROVED N302]. The
  participant field whose key equals the charge's key calls it, **by the field's type**: a consent counts the
  amount once (a `1`), a number field whose stored decimals are 0 counts it a
  positive whole `n` times, and every other type charges nobody. A charge key
  no field uses charges nobody, with no warning. The component is the guard:
  a number field with decimals is no multiplier, however it came to have the
  key (N13); the save refuses such a field too, as an early refusal. The
  component reads each field's type and decimals from the registration's
  facts (`RegistrationFacts::fieldKind()`), never `ParticipantFields::of()`.
- The save refuses: a key given twice, a key that is the donation's, a key
  that does not match `^[a-z][a-z0-9_]*$` or holds more than 40 characters,
  a label outside 1 to 191 characters, a malformed amount, more than 50
  charges, a property besides `key`, `label`, `amount`, `type`, `shareable`, `payer` and
  `payer_field`, a `shareable` that is not a boolean, a `payer` that is not a
  payer-kind ID, a `shareable` beside another payer than the participant (D4), a `shareable` beside a
  payer question, a payer question whose key is the charge's own, the donation's, another charge's key or
  another payer question's, whose label is outside 1 to 191 characters, or whose options are not 2 to 10
  with unique values, malformed labels and payers that are not payer-kind IDs,
  a type besides `consent` and `number`,
  a key a staff or system field holds, a declared field of another type, a
  number field with the charge's key that allows decimals, and a number charge
  whose key a form of the event holds as a number field with other decimals
  (`FieldDecimalsHeld`, at the preview and again at the apply, so adopting the
  key never closes a form). Whether a named payer kind applies is not the save's
  check: `Pricing\Api\MoneySettings` judges it in the preview and the apply
  (the component answers its names through `Pricing\Api\NamesPayers`).
- An extra charge has no condition. Each charge is **its own** ledger line,
  `extras:<key>`, on the payer it names (the materializer keeps one line source
  per item and payer, `FeeTargets::ofItems()`); a charge key holds at most 40
  characters, the most an item key takes. Removing a charge, or a registration
  that no longer owes it, reverses that charge's line alone; changing the
  charge's payer reverses the old payer's line and writes the new payer's, and
  changing or clearing a payer answer does the same. While an open registration
  holds a payer answer, the preview and the save refuse removing that option,
  removing the payer question or changing its key (`ChargeRemovalGuard`,
  `refuseRemovingChosen()` per held option value); changing an option's payer
  is allowed. The component names
  the line with the charge's label (`Pricing\Api\NamedFeeComponent`), found by
  its source key; a removed charge's lines carry no name at all. [UNAPPROVED R485]
- The donation is the value of the event's number field with the fixed key
  `adomany`, set by Kaláka: one per event, as its own `donation` line, charged
  exactly as stored (no whole-number rule; the form field's settings decide
  decimals). Only a number field is the donation: a consent or a text field
  with the key `adomany` is not. Empty, 0, a negative value or an event
  without that field writes no line. It has no setting and no use case of its
  own: the key alone decides, and the extras' save declares the field. Its line
  is named with that participant field's own title (read by event through
  `ParticipantFields\Api\ParticipantFields`), and left unnamed — „Díj” — while
  the event has no such field or its title is empty. The key is also declared
  as one the component charges whatever the event's settings say
  (`Pricing\Api\ChargesFixedKeys`), so a form's price preview refreshes on it
  before that save has declared the field. [UNAPPROVED R550]
- Whether a field a charge or the donation meets is money-relevant is N5's
  open question; the lock is S60's.
- The extra charges change only through `kalaka/set-extra-charges`, the save
  step of a money settings apply (`Api\Extras::propose()` with
  `Pricing\Api\MoneySettings`): preview, then apply. A number field with a
  charge's key is checked against the event's participant fields before
  anything is saved. The extras component is a
  `Pricing\Api\ConfigurableFeeComponent`: the money settings file of
  `wp kalaka money-settings` reads and writes its settings through
  `settingsToArray()` and `settingsFromArray()`, which only call
  `Api\Extras`; `shareable` (false when a charge leaves it out) and `payer` (the
  participant when a charge leaves it out) are written and read with them, and
  `payer_field` (only when a charge carries a payer question) after `payer`;
  `show` prints `payer` after `shareable`, so its own output applies unchanged.
  The component names its charges' payer kinds through `Pricing\Api\NamesPayers`
  for the money settings check. The donation has no setting, so it is not
  configurable.
- Only this module writes `kalaka_extras_charges`; `ChargeRepository` is its
  only writer.
- No Hungarian text besides the number field's editor strings and refusals
  and the donation field's title `Adomány`: a charge's label
  is the organizers' own setting.

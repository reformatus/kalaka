# Extras

Extra charges and the donation: a core module (`extras`). Two fee components at the extras stage, `extras` (each
charge a registration owes is its own line, `extras:<key>`, on its fixed `payer`) and `donation` (the value of the
event's number field with the fixed key `adomany`, on its own line, with no setting, the participant's). A charge's
`payer` is the participant unless set. A charge may be `shareable` (only the participant's): the congregation
share takes what the registration owes for those charges into its base, through the component's
`Pricing\Api\OwesShareable` and the plain read `Api\Extras::shareableOwed()`; the charge's own line stays the
participant's.

A charge declares its participant field when the charges are saved (key = the charge's key, a consent or a number by the
charge's `type`, consent when none is given, the charge's label as the title; `extension` source, form-writable). A
form field joins it by the key and never creates it; a form field of the same type that already holds the key is
adopted, a staff or system field or another type refuses the save, and so does a form of the event that holds a
number charge's key as a number field with other decimals (`FieldDecimalsHeld`). The field calls
the charge (a consent charges once, a whole number `n` charges `n` times). The same save declares the donation's
number field `adomany`, with or without charges.

The table, created by the schema in `Module.php`: `kalaka_extras_charges` (only `Charges/ChargeRepository` writes
it; `shareable` is its `tinyint(1)`, 0 for a row saved before the column, and `payer` its varchar(50), the
participant for a row saved before that column). There is no tariff snapshot.

`Charges/` holds `ChargeRecord` and `ChargeRepository`, `ChargesInput` (reads the charges as sent, for the preview
and the save; a key holds at most 40 characters, a charge names one payer, and a `shareable` charge is the
participant's), `ChargeField` (the check of the field a key already has: no other
staff or system field, no other type, and a number multiplier takes whole numbers),
`ChargeRemovalGuard` (no charge an open registration chose is taken out, and none a contributed caller points at: `ChargePointed`) and the admin use case `SetExtraCharges`
(`kalaka/set-extra-charges`; full access only). `ExtrasComponent`
and `Donation/DonationComponent` are the fee components.

`Api/` holds `Extras` (`charges()`, `shareableOwed()`, and `propose()`, which gives a `ProposedExtras` for
`Pricing\Api\MoneySettings::preview()` and `apply()`), `Charge`, the caller contract `ExtraChargeCaller` (a
second caller of an extra charge) with `ExtraChargeSettings` (a caller whose settings the money settings file
carries), `ExtraChargePreviewCaller` (its apply-time preview version) and `ProvidesCharges` (the component that
says the charges a preview composes), and the wrapper components `ExtraChargeComponent` and
`SettingsExtraChargeComponent`.

Entry points: none of its own; the settings screen is S72's.

# Kaláka – Foglalók

The deposits extension plugin (`kalaka-deposits`, module `deposits`): it stores the deposit amount of
each event and sets the confirmation threshold, the status page's deposit payment request and the retention
rule that read it, and carries the amount in the money settings. It uses only core's public API
([Packaging](../../docs/architecture/modules-and-extensions.md#packaging)).

Table, created by the schema in `Module.php`: `kalaka_deposit_settings` (event, amount as decimal text in
the event's currency); only `DepositSettingsRepository` writes it. An event without a row has no deposit.

At the module root: `DepositComponent` (the component `deposit`, contributed in `Module::contribute()` as
the fee component and the retention rule; it implements `ConfirmationThreshold` and `RetentionRule`),
`Retention/DepositRetention` (the shared cap, participant first), `DepositSettings` and
`DepositSettingsRepository`, `DepositInput` (the amount's checks) and the admin use case `SetDeposit`
(`kalaka/set-deposit`; full access only). `Api/` holds `Deposits` (`amount()`, and
`propose()`, which gives a `ProposedDeposit` for `Pricing\Api\MoneySettings::preview()` and `apply()`).

Entry points: none. The money settings file carries it as `"deposit": {"amount": "10000"}` (`{"amount": null}`
turns it off), so `wp kalaka money-settings show`, `preview` and `apply` read, preview and save it, and the
apply re-evaluates every open registration. The amount is greater than zero, with at most two decimals (N829).
The component writes no fee line: it sets the registration-wide threshold and the retention rule `deposit`.

There is no screen, route or participant text. The code is in `src/Deposits/` (see its `AGENTS.md`); tests
are in `tests/integration/`.

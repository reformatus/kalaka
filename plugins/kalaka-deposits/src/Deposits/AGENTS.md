# Deposits

Deposits is one extension plugin, `kalaka-deposits` (module `deposits`), that uses only core's
public API ([Packaging](../../../../docs/architecture/modules-and-extensions.md#packaging)).
It stores the per-event deposit amount, and its one `deposit` component reads it as the registration-wide
confirmation threshold, the status page's deposit payment request and the retention rule (money.md,
[Confirmation](../../../../docs/architecture/money.md#confirmation) and
[Withdrawal, removal and substitution](../../../../docs/architecture/money.md#withdrawal-removal-and-substitution)).

## Sections it implements

- money.md: [Confirmation](../../../../docs/architecture/money.md#confirmation) and
  [Withdrawal, removal and substitution](../../../../docs/architecture/money.md#withdrawal-removal-and-substitution)
  (the deposit extension's seam: the threshold, the advance and "retain up to the deposit").
- money.md: [Money settings apply](../../../../docs/architecture/money.md#money-settings-apply)
  (the deposit is a component of the money settings: preview → confirm → apply, and the apply re-evaluates).
- modules-and-extensions.md:
  [The Module interface](../../../../docs/architecture/modules-and-extensions.md#the-module-interface),
  [Extensions in view](../../../../docs/architecture/modules-and-extensions.md#extensions-in-view),
  [Schema ownership](../../../../docs/architecture/modules-and-extensions.md#schema-ownership).

## Invariants

- This plugin stores only the per-event deposit amount: one row in `kalaka_deposit_settings`, keyed by the
  event, `amount` decimal text in the event's currency. No row means no deposit. Only this module writes the
  table, `DepositSettingsRepository` being its only writer.
- The deposit changes only through `kalaka/set-deposit`, the save step of a money settings apply
  (`Api\Deposits::propose()` with `Pricing\Api\MoneySettings`): preview, then apply. Turning it off deletes
  the row only.
- The component `deposit` is a `Pricing\Api\ConfigurableFeeComponent`: the money settings file of
  `wp kalaka money-settings` reads and writes it through `settingsToArray()` and `settingsFromArray()`: the
  first reads the stored row, the second proposes through `Api\Deposits`. It composes last (the extras stage)
  and writes no fee line.
- The same instance is contributed as the fee component and as the retention rule `deposit`
  (`Contributions::feeComponent()` and `retentionRule()`). It implements `Pricing\Api\ConfirmationThreshold`:
  the event's deposit as the amount every payer's payments together must reach, or null without a row (core's
  per-payer full amounts). It also implements `Pricing\Api\RetentionRule`: min(paid, deposit), the participant
  counted first (`Retention\DepositRetention`), and no row keeps nothing. `RetentionRules::all()` lists it, so
  `SetRetention` accepts the ID.
- A proposed amount (`Api\ProposedDeposit::component()`, for a money settings preview and apply) replaces the
  stored one in both the threshold and the retention; a proposed removal (null) means no deposit, not a read of
  the stored row.
- The amount is a positive decimal text with at most two decimals; `0`, `0.00` and a negative are refused
  (N829). It is not turned into money at save; the threshold and the retention read it as `Money` in the event's
  currency.
- No screen, route or participant text. The command line is `wp kalaka money-settings`, core's.

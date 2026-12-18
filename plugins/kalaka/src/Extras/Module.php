<?php

declare(strict_types=1);

namespace Kalaka\Extras;

use Kalaka\Extras\Donation\DonationComponent;
use Kalaka\Foundation\Api\Module\AbstractModule;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Foundation\Api\Module\Schema;

/**
 * Extra charges and the donation (money.md, "Core money scope"): two fee components at the extras stage. An
 * event's extra charges are a key, a label, an amount, a type (a consent or a number), whether the
 * congregation share may cover them (`shareable`, no unless set) and the payer whose line they are (`payer`, the
 * participant unless set) — or an optional payer question (`payer_field`), whose options each fix a payer
 * instead; each charge declares the participant field
 * with its key and type when it is saved, a form field joins it by the key, and each charge is its own
 * `extras:<key>` line. The donation is the event's number field with the fixed
 * key `adomany`, as its own `donation` line, with no setting; the same save declares that field. Core, not a
 * plugin.
 */
final class Module extends AbstractModule
{
    /**
     * An event's extra charges, one row per charge, keyed by (event ID, charge key); `position` is the
     * order. The participant field with the same key, which the charge declares, calls it. The amounts are read
     * as they are now: there is no tariff snapshot. `shareable` says the congregation share may cover the
     * charge; a row saved before the column reads `0`. `payer` is the payer-kind ID whose line the charge is;
     * a row saved before the column reads `participant`. `payer_field` is the charge's optional payer question
     * as JSON; a row saved before the column reads NULL (no payer question).
     */
    private const CHARGES = <<<'SQL'
CREATE TABLE {prefix}kalaka_extras_charges (
  event_id bigint(20) unsigned NOT NULL,
  charge_key varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
  position int(10) unsigned NOT NULL,
  label varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci NOT NULL,
  amount decimal(26,8) NOT NULL,
  currency char(3) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
  shareable tinyint(1) NOT NULL DEFAULT 0,
  payer varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci NOT NULL DEFAULT 'participant',
  payer_field longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci DEFAULT NULL,
  version int(10) unsigned NOT NULL,
  PRIMARY KEY  (event_id,charge_key)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci
SQL;

    public function id(): string
    {
        return 'extras';
    }

    /** During 0.x a minor bump of VERSION updates this range in the same change. */
    public function requiresApi(): string
    {
        return '>=' . KALAKA_VERSION;
    }

    public function schema(): Schema
    {
        return new Schema(5, [self::CHARGES], [
            5 => self::payerFieldColumn(...),
        ]);
    }

    /**
     * Schema step 5: `kalaka_extras_charges.payer_field` (a charge's optional payer question). dbDelta adds
     * the column with its NULL default before the steps run, so no stored row changes; the step only marks
     * the version transition and is safe to run again.
     */
    private static function payerFieldColumn(): void
    {
    }

    public function contribute(Contributions $to): void
    {
        $to->feeComponent(new ExtrasComponent());
        $to->feeComponent(new DonationComponent());
    }

    public function boot(): void
    {
    }
}

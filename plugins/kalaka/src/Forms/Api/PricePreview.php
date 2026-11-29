<?php

declare(strict_types=1);

namespace Kalaka\Forms\Api;

/**
 * The price preview block (S75, events-and-forms.md "Forms implementation"): a placeable block with no
 * attributes that shows what the participant and the congregation would owe if the form were submitted now,
 * from the answers as they stand. One per page; registration forms only.
 */
final class PricePreview
{
    public const BLOCK = 'kalaka/price-preview';
}

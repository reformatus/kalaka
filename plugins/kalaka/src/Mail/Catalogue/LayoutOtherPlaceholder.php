<?php

declare(strict_types=1);

namespace Kalaka\Mail\Catalogue;

use Kalaka\Foundation\Api\Error\RuleViolation;

/**
 * A layout with a typed placeholder outside the keys every mail's context holds (mail.md, "Configuration"): a
 * refusal of `SetEventMailLayout`, with its own code and the text it always had. [UNAPPROVED T1562]
 */
final class LayoutOtherPlaceholder extends RuleViolation
{
    public function __construct()
    {
        parent::__construct(SetEventMailLayout::OTHER_PLACEHOLDER);
    }

    public function errorCode(): string
    {
        return 'kalaka_mail_layout_other_placeholder';
    }
}

<?php

declare(strict_types=1);

namespace Kalaka\Foundation\Api\Evaluation;

use Kalaka\Foundation\Evaluation\EvaluationFailureRepository;
use Kalaka\Registrations\Api\RegistrationKey;

/**
 * The plain read of one registration's "evaluation failed" flag (foundation.md, "Failures"): the rule that
 * failed, for a screen that shows it (the registration detail's money state row). A read writes nothing.
 */
final class EvaluationFailures
{
    public function __construct(private readonly EvaluationFailureRepository $flags = new EvaluationFailureRepository())
    {
    }

    /** The rule the registration's flag names, or null when it carries no flag. A plain read. */
    public function ruleOf(RegistrationKey $key): ?string
    {
        return $this->flags->find($key)?->rule;
    }
}

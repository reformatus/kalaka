<?php

declare(strict_types=1);

namespace Kalaka\Extras\Api;

/**
 * A caller that can hand the money settings preview its apply-time version: the version that answers as the
 * apply's re-evaluation will, against the proposed settings and the current decisions, without writing. The
 * caller's component asks for it when the preview builds its proposed component list.
 */
interface ExtraChargePreviewCaller extends ExtraChargeCaller
{
    /** @param list<\Kalaka\Pricing\Api\FeeComponent> $components the proposed component list */
    public function previewCaller(array $components): ExtraChargeCaller;
}

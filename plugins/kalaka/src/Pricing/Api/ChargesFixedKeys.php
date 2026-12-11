<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

/**
 * A fee component that charges some participant field keys whatever the event's settings say, so a form's price
 * preview takes those keys as triggers before anything has declared the fields they belong to (S75). Core's
 * Extras declares its donation's `adomany` this way: the key alone decides the charge, while only the extras' save
 * declares that field. A plain read of the component's own declaration: it reads no event and writes nothing.
 * [UNAPPROVED N1950]
 */
interface ChargesFixedKeys extends FeeComponent
{
    /**
     * The participant field keys this component charges by, whatever the event's settings say.
     *
     * @return list<string>
     */
    public function fixedFieldKeys(): array;
}

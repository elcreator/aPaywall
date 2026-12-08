<?php

namespace Elcreator\aPaywall\Purchases;

/** The `products` configuration cannot be used. The message lists every problem found. */
final class InvalidProductConfig extends \InvalidArgumentException
{
    /** @param list<string> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct("aPaywall: invalid `products` configuration:\n- " . implode("\n- ", $problems));
    }
}

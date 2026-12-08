<?php

namespace Elcreator\aPaywall\Purchases;

/** A product names an EVO user group that does not exist. */
final class MissingGroup extends \RuntimeException
{
    public function __construct(public readonly string $group)
    {
        parent::__construct('aPaywall: EVO user group "' . $group . '" of a product does not exist; create it, then redeliver.');
    }
}

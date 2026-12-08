<?php

namespace Elcreator\aPaywall\Credits;

/** @internal Rolls a credit spend back; `result` is what Credits::spend() answers. */
final class SpendAborted extends \RuntimeException
{
    public function __construct(public readonly string $result)
    {
        parent::__construct($result);
    }
}

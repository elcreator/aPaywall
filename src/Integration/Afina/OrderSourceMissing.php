<?php

namespace Elcreator\aPaywall\Integration\Afina;

/** No shop order source is bound, so orders cannot be read. */
final class OrderSourceMissing extends \RuntimeException
{
}

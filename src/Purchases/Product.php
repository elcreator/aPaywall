<?php

namespace Elcreator\aPaywall\Purchases;

/** A one-off product of the `products` configuration. */
final readonly class Product
{
    /**
     * @param string $sku uppercase
     * @param array<string, string> $files file key => path in the download store
     * @param string|null $group EVO user group the buyer joins
     * @param string|null $level level code from which it is downloadable without buying
     */
    public function __construct(
        public string $sku,
        public string $label,
        public array $files,
        public ?string $group,
        public bool $credit,
        public ?string $level,
    ) {
    }
}

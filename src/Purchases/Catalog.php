<?php

namespace Elcreator\aPaywall\Purchases;

use Elcreator\aPaywall\Levels\Levels;

/**
 * The `products` configuration: which SKUs grant what. Validated as a whole, so one broken entry
 * stops every grant (and every download) instead of granting a partial set.
 */
final class Catalog
{
    public const FILE_KEY = '/^[A-Za-z0-9._-]{1,64}$/D';
    public const SKU = '/^[A-Z0-9][A-Z0-9._-]{0,63}$/D';

    /** @param array<string, Product> $bySku */
    private function __construct(private array $bySku)
    {
    }

    /**
     * @param mixed $config the `products` map
     * @throws InvalidProductConfig listing every problem
     */
    public static function fromConfig(mixed $config, Levels $levels): self
    {
        if ($config === null) {
            return new self([]);
        }

        if (!is_array($config)) {
            throw new InvalidProductConfig(['`products` must be a map of SKU to product.']);
        }

        $problems = [];
        $products = [];
        $levelGroups = array_map('mb_strtolower', $levels->groupNames());

        foreach ($config as $key => $entry) {
            $sku = strtoupper(trim((string) $key));
            $name = 'product "' . $key . '"';

            if (!preg_match(self::SKU, $sku)) {
                $problems[] = $name . ': the SKU must be 1-64 letters, digits, ".", "_" or "-".';
                continue;
            }

            if (isset($products[$sku])) {
                $problems[] = $name . ': SKU ' . $sku . ' is listed twice (SKUs are compared in any case).';
                continue;
            }

            if (!is_array($entry)) {
                $problems[] = $name . ': must be a map with label, files, group, credit, level.';
                continue;
            }

            $files = [];

            foreach ((array) ($entry['files'] ?? []) as $fileKey => $path) {
                if (!is_string($fileKey) || !preg_match(self::FILE_KEY, $fileKey)) {
                    $problems[] = $name . ': file key "' . $fileKey . '" must be 1-64 letters, digits, ".", "_" or "-".';
                    continue;
                }

                if (!is_string($path) || !self::safePath($path)) {
                    $problems[] = $name . ': the path of file "' . $fileKey . '" must be relative, without "..", "\\" or a scheme.';
                    continue;
                }

                $files[$fileKey] = ltrim($path, '/');
            }

            $group = isset($entry['group']) && trim((string) $entry['group']) !== '' ? trim((string) $entry['group']) : null;

            if ($group !== null && in_array(mb_strtolower($group), $levelGroups, true)) {
                $problems[] = $name . ': group "' . $group . '" grants a level; a refund would take the level away. Use a group of its own.';
            }

            $level = isset($entry['level']) && trim((string) $entry['level']) !== '' ? trim((string) $entry['level']) : null;

            if ($level !== null && !$levels->has($level)) {
                $problems[] = $name . ': level "' . $level . '" is not one of: ' . implode(', ', $levels->codes()) . '.';
            }

            if ($group === null && (array) ($entry['files'] ?? []) === []) {
                $problems[] = $name . ': grants nothing; give it files or a group.';
            }

            $products[$sku] = new Product(
                $sku,
                trim((string) ($entry['label'] ?? '')) ?: $sku,
                $files,
                $group,
                (bool) ($entry['credit'] ?? false),
                $level,
            );
        }

        if ($problems !== []) {
            throw new InvalidProductConfig($problems);
        }

        return new self($products);
    }

    public function get(string $sku): ?Product
    {
        return $this->bySku[strtoupper(trim($sku))] ?? null;
    }

    /** @return array<string, Product> */
    public function all(): array
    {
        return $this->bySku;
    }

    /**
     * The products of a set of shop SKUs, each once.
     *
     * @param iterable<string> $skus
     * @return array<string, Product>
     */
    public function forSkus(iterable $skus): array
    {
        $found = [];

        foreach ($skus as $sku) {
            if (($product = $this->get((string) $sku)) !== null) {
                $found[$product->sku] = $product;
            }
        }

        return $found;
    }

    /** @return list<string> */
    public function groupNames(): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (Product $p) => $p->group, $this->bySku))));
    }

    private static function safePath(string $path): bool
    {
        $path = trim($path);

        return $path !== '' && !str_contains($path, '\\') && !str_contains($path, "\0") && !preg_match('~^[a-z][a-z0-9+.-]*:~i', $path)
            && !in_array('..', explode('/', $path), true);
    }
}

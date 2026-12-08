<?php

namespace Elcreator\aPaywall\Downloads;

use Elcreator\aPaywall\Purchases\Catalog;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\Purchases\Product;
use Elcreator\aPaywall\Purchases\Rights;

/** The files a user may download now, and the check behind every download link. */
final class Downloads
{
    /**
     * @param Catalog|\Closure(): Catalog $catalog
     * @param \Closure(string $token): string $urlOf the download URL of a token
     */
    public function __construct(
        private Catalog|\Closure $catalog,
        private readonly Rights $rights,
        private readonly Entitlements $entitlements,
        private readonly LinkSigner $signer,
        private readonly int $linkMinutes,
        private readonly \Closure $urlOf,
    ) {
    }

    /**
     * Products with files the user may download, each with fresh links. With an order, only the
     * products that order granted the user (the thank-you page); otherwise every product the user
     * owns or whose `level` they have.
     *
     * @return list<array{sku: string, label: string, files: list<array{key: string, name: string, url: string}>}>
     */
    public function entries(int $userId, ?string $orderSource = null, ?string $orderId = null): array
    {
        if ($userId <= 0) {
            return [];
        }

        $catalog = $this->catalog();
        $products = $catalog->forSkus($this->entitlements->activeSkus($userId, $orderSource, $orderId));

        if ($orderId === null) {
            foreach ($catalog->all() as $product) {
                if (!isset($products[$product->sku]) && $this->rights->byLevel($userId, $product)) {
                    $products[$product->sku] = $product;
                }
            }
        }

        $entries = [];

        foreach ($products as $product) {
            if ($product->files === []) {
                continue;
            }

            $files = [];

            foreach ($product->files as $key => $path) {
                $token = $this->signer->token($userId, $product->sku, $key, max(1, $this->linkMinutes) * 60);
                $files[] = ['key' => $key, 'name' => basename($path), 'url' => ($this->urlOf)($token)];
            }

            $entries[] = ['sku' => $product->sku, 'label' => $product->label, 'files' => $files];
        }

        return $entries;
    }

    /**
     * The file behind a link, when the link is genuine and unexpired, was issued to the signed-in
     * user, names a configured file, and the user may have the product now.
     *
     * @return array{product: Product, key: string, path: string, name: string}|null
     */
    public function resolve(#[\SensitiveParameter] string $token, int $sessionUserId): ?array
    {
        $data = $sessionUserId > 0 ? $this->signer->verify($token) : null;

        if ($data === null || $data['user'] !== $sessionUserId) {
            return null;
        }

        $product = $this->catalog()->get($data['sku']);
        $path = $product?->files[$data['file']] ?? null;

        if ($product === null || $path === null || !$this->rights->can($sessionUserId, $product)) {
            return null;
        }

        return ['product' => $product, 'key' => $data['file'], 'path' => $path, 'name' => basename($path)];
    }

    private function catalog(): Catalog
    {
        return $this->catalog instanceof \Closure ? ($this->catalog = ($this->catalog)()) : $this->catalog;
    }
}

<?php

namespace Elcreator\aPaywall\Withdrawal;

use Elcreator\aPaywall\Purchases\Catalog;
use Elcreator\aPaywall\Support\Site;
use Elcreator\aPaywall\Support\Text;
use Illuminate\Database\Eloquent\Model;

/**
 * sCommerce checkout hooks for orders with products of the catalog (digital content), by event
 * name only, so sCommerce classes are never loaded:
 *
 * - `sCommerce.CheckoutValidationRules`: the waiver checkbox becomes a known field, required when
 *   the order data lists such a product, or a quick order names one (`productId`); otherwise it is
 *   checked only when sent (`sometimes`), since `accepted` fails an absent field even when nullable;
 * - `sCommerce.BeforeOrderCreate`: checks it again (setOrderData() validates only the fields sent,
 *   quick orders have their own form), refuses a guest (a guest order grants nothing) and writes the
 *   consent to `meta.apaywall.withdrawal`. Refusals are InvalidArgumentException, which sCommerce
 *   answers with the message;
 * - `sCommerce.OrderCreated`: copies the consent with the order id into its own table, because later
 *   edits of the order may overwrite `meta`.
 *
 * With selling off (the package is switched off) only `BeforeOrderCreate` is used, and it refuses every
 * order with a catalog product: nothing digital is sold, and nothing without the waiver.
 *
 * A configuration that cannot be read never reaches the shopper: the field stays optional, and the
 * order is refused with a generic message (it might hold digital content nobody could deliver).
 *
 * Legal basis: LB-EU-DIGITAL-WAIVER, LB-SK-DIGITAL-WAIVER; the stored consent: LB-EU-WAIVER-CONFIRMATION,
 * LB-SK-WAIVER-CONFIRMATION (docs/legal-basis.md).
 */
final class CheckoutGuard
{
    public const ORDER_SOURCE = 'scommerce';
    public const META_KEY = 'apaywall';

    /** @param Catalog|\Closure(): Catalog $catalog */
    public function __construct(
        private Catalog|\Closure $catalog,
        private readonly WithdrawalSettings $settings,
        private readonly Consents $consents,
        private readonly Site $site,
        private readonly bool $requireSignIn = true,
        private readonly ?ShopLines $lines = null,
        private readonly bool $selling = true,
    ) {
    }

    /** @param array{data?: array, rules?: array, context?: string} $payload `rules` is a reference into sCommerce */
    public function rules(array $payload): void
    {
        if (!array_key_exists('rules', $payload) || !is_array($payload['rules'])) {
            return;
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        try {
            // A quick order of one product carries no lines: they are read as sCommerce will build them.
            $quick = is_array($data['products'] ?? null) ? null : ShopLines::quickProduct($data);
            $lines = $quick !== null && $this->lines !== null ? ($this->lines->product(...$quick) ?? []) : (is_array($data['products'] ?? null) ? $data['products'] : []);
            $digital = $this->digitalSkus($lines) !== [];
        } catch (\Throwable $e) {
            $this->site->logWarning('aPaywall: checkout rules without the waiver check: ' . $e->getMessage());
            $digital = false;
        }

        // Never dropped: setOrderData() keeps only fields with a rule, so a ticked box sent there must stay known.
        $payload['rules'][$this->settings->field] = $digital ? ['required', 'accepted'] : ['sometimes', 'accepted'];
    }

    /** @param array{order?: mixed, data?: array, source?: string} $payload */
    public function beforeCreate(array $payload): void
    {
        $order = $payload['order'] ?? null;

        if (!$order instanceof Model) {
            return;
        }

        try {
            $skus = $this->digitalSkus(self::lines($order->getAttribute('products')));
        } catch (\Throwable $e) {
            $this->site->logWarning('aPaywall: an order was refused because the products configuration cannot be read: ' . $e->getMessage());

            throw new \InvalidArgumentException(Text::get('withdrawal_unavailable'));
        }

        if ($skus === []) {
            return;
        }

        if (!$this->selling) {
            throw new \InvalidArgumentException(Text::get('selling_off'));
        }

        if ($this->requireSignIn && (int) $order->getAttribute('user_id') <= 0) {
            throw new \InvalidArgumentException(Text::get('checkout_sign_in'));
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        if (!WithdrawalSettings::accepted($data[$this->settings->field] ?? null)) {
            throw new \InvalidArgumentException(Text::get('withdrawal_required', ['days' => $this->settings->periodDays]));
        }

        if (method_exists($order, 'hasOptionalColumn') && !$order->hasOptionalColumn('meta')) {
            $this->site->logWarning('aPaywall: the sCommerce order meta column is missing, so a withdrawal waiver cannot be stored; run the sCommerce migrations.');

            throw new \InvalidArgumentException(Text::get('withdrawal_unavailable'));
        }

        $meta = $order->getAttribute('meta');
        $meta = is_array($meta) ? $meta : (is_string($meta) ? (array) json_decode($meta, true) : []);
        $meta[self::META_KEY] = is_array($meta[self::META_KEY] ?? null) ? $meta[self::META_KEY] : [];
        $meta[self::META_KEY]['withdrawal'] = [
            'accepted_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'text_version' => $this->settings->textVersion,
            'period_days' => $this->settings->periodDays,
            'skus' => $skus,
        ];
        $order->setAttribute('meta', $meta);
    }

    /** @param array{orderId?: int, order?: mixed} $payload never throws: the order is already committed */
    public function created(array $payload): void
    {
        try {
            $order = $payload['order'] ?? null;
            $orderId = (int) ($payload['orderId'] ?? ($order instanceof Model ? $order->getKey() : 0));

            if (!$order instanceof Model || $orderId <= 0) {
                return;
            }

            $meta = $order->getAttribute('meta');
            $meta = is_array($meta) ? $meta : (is_string($meta) ? (array) json_decode($meta, true) : []);
            $consent = $meta[self::META_KEY]['withdrawal'] ?? null;

            if (!is_array($consent) || !is_string($consent['accepted_at'] ?? null)) {
                return;
            }

            $acceptedAt = (new \DateTimeImmutable($consent['accepted_at']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $this->consents->record(
                self::ORDER_SOURCE,
                (string) $orderId,
                (int) $order->getAttribute('user_id'),
                (string) ($consent['text_version'] ?? ''),
                (int) ($consent['period_days'] ?? 0),
                array_values(array_map('strval', (array) ($consent['skus'] ?? []))),
                $acceptedAt,
                self::environmentOf($payload['environment'] ?? ($meta['integration']['environment'] ?? null)),
            );
        } catch (\Throwable $e) {
            $this->site->logWarning('aPaywall: the withdrawal waiver of an order could not be copied: ' . $e->getMessage());
        }
    }

    /**
     * @param list<mixed> $lines order lines as sCommerce stores them
     * @return list<string> catalog SKUs among them
     */
    public function digitalSkus(array $lines): array
    {
        $catalog = $this->catalog instanceof \Closure ? ($this->catalog = ($this->catalog)()) : $this->catalog;
        $skus = [];

        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }

            foreach (['sku', 'product_sku', 'variant_sku'] as $key) {
                if (is_scalar($line[$key] ?? null) && ($product = $catalog->get((string) $line[$key])) !== null) {
                    $skus[$product->sku] = $product->sku;
                }
            }
        }

        return array_values($skus);
    }

    private static function environmentOf(mixed $value): string
    {
        return $value === 'test' ? 'test' : 'live';
    }

    /** @return list<mixed> */
    private static function lines(mixed $products): array
    {
        if (is_string($products)) {
            $products = json_decode($products, true);
        }

        return is_array($products) ? array_values($products) : [];
    }
}

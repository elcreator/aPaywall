<?php

use Elcreator\aPaywall\Credits\CreditGrant;
use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Downloads\FileStore;
use Elcreator\aPaywall\Downloads\LocalFileStore;
use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Purchases\PurchaseOrder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Helpers for products, orders, credits and downloads. Prefixed `pw` like the rest. */

/**
 * Products for a level configuration. None uses the SKUs of the stand: any SKU must work.
 * `PACK-LIB` is free to download from the highest level.
 *
 * @param list<array<string, mixed>> $levels
 * @return array<string, array<string, mixed>>
 */
function pwProducts(array $levels): array
{
    return [
        'pack-alpha' => ['label' => 'Alpha pack', 'files' => ['zip' => 'packs/alpha.zip'], 'credit' => true],
        'PACK-BETA' => ['label' => 'Beta pack', 'files' => ['zip' => 'packs/beta.zip', 'guide' => 'packs/Beta guide é.pdf'], 'credit' => true],
        'PACK-LIB' => ['label' => 'Library pack', 'files' => ['zip' => 'packs/lib.zip'], 'credit' => true, 'level' => Levels::fromConfig($levels)->highest()->code],
        'RAW-ONE' => ['label' => 'Raw set', 'files' => ['zip' => 'raw/one.zip']],
        'COURSE-X' => ['label' => 'Course X', 'group' => 'Course X readers'],
        'COURSE-Y' => ['label' => 'Course Y', 'group' => 'Course Y readers', 'files' => ['notes' => 'courses/y.pdf'], 'credit' => true],
    ];
}

/**
 * pwBoot() plus products, their course groups, the purchase settings and a download store in a
 * fresh temporary directory with every product file in it.
 *
 * @param array<string, mixed> $settings merged over the shop defaults
 */
function pwShop(array $levels, array $settings = []): string
{
    $root = sys_get_temp_dir() . '/apaywall-test-' . bin2hex(random_bytes(4));
    $products = $settings['products'] ?? pwProducts($levels);
    unset($settings['products']);

    pwBoot($levels, array_replace_recursive(['downloads' => ['root' => $root, 'key' => str_repeat('ab', 32)]], $settings));
    PwState::$app['config']->set('cms.settings.aPaywall.products', $products);

    foreach ($products as $product) {
        if (isset($product['group'])) {
            pwCourseGroup($product['group']);
        }

        foreach ((array) ($product['files'] ?? []) as $path) {
            // Deliberately unsafe paths of broken-catalog tests are never written.
            if (!is_string($path) || str_contains($path, '..')) {
                continue;
            }

            is_dir(dirname($root . '/' . $path)) || mkdir(dirname($root . '/' . $path), 0777, true);
            file_put_contents($root . '/' . $path, 'FILE:' . $path);
        }
    }

    PwState::$app->instance(FileStore::class, new LocalFileStore($root));
    PwState::$downloadRoot = $root;
    register_shutdown_function('pwRemoveTree', $root);

    return $root;
}

function pwRemoveTree(string $path): void
{
    if (is_file($path) || is_link($path)) {
        unlink($path);

        return;
    }

    foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            pwRemoveTree($path . '/' . $entry);
        }
    }

    is_dir($path) && rmdir($path);
}

/** An EVO user group for a course, with a document group of its own (like pwGroup()). */
function pwCourseGroup(string $name): int
{
    return pwGroup($name);
}

/** @return list<string> EVO group names of a user */
function pwGroupsOf(int $userId): array
{
    return DB::table('member_groups')->join('membergroup_names', 'membergroup_names.id', '=', 'member_groups.user_group')
        ->where('member_groups.member', $userId)->orderBy('membergroup_names.name')->pluck('membergroup_names.name')->all();
}

/** @param list<string> $skus */
function pwOrder(int $userId, array $skus, int $paymentStatus = 3, int $status = 2, string $id = '501', string $environment = 'live', bool $deleted = false): PurchaseOrder
{
    return new PurchaseOrder('scommerce', $id, $environment, $userId, $status, $paymentStatus, $deleted, $skus);
}

/** How often the user's revision was bumped: a row starts at a clock-based multiple of 1000, plus one. */
function pwBumps(int $userId): int
{
    return pwRevision($userId) % 1000;
}

function pwRevision(int $userId): int
{
    return (int) DB::table('paywall_access_revisions')->where('user_id', $userId)->value('revision');
}

/** Download credits for a user, open now unless the period is given. */
function pwCredits(int $userId, int $quantity, string $id = 'inv_1:downloads', string $start = '-1 day', string $end = '+29 days', string $environment = 'live'): bool
{
    return PwState::$app->make(Credits::class)->grant(new CreditGrant(
        $id,
        $userId,
        $environment,
        $quantity,
        new DateTimeImmutable($start, new DateTimeZone('UTC')),
        new DateTimeImmutable($end, new DateTimeZone('UTC')),
    ));
}

/** @return array<string, mixed> a valid AllowanceGranted payload */
function pwAllowance(int $userId, array $overrides = []): array
{
    return $overrides + [
        'allowance_id' => 'in_1001:downloads',
        'environment' => 'live',
        'local_user_id' => (string) $userId,
        'allowance' => 'downloads',
        'quantity' => 1,
        'period_start' => gmdate('Y-m-d\TH:i:s\Z', time() - 86400),
        'period_end' => gmdate('Y-m-d\TH:i:s\Z', time() + 29 * 86400),
        'subscription_id' => 'sub_1',
    ];
}

/** An sCommerce order model as the checkout hooks get it, without sCommerce. */
final class PwShopOrder extends Model
{
    protected $table = 'pw_shop_orders';
    protected $guarded = [];
    protected $casts = ['products' => 'array', 'meta' => 'array'];
    public $timestamps = false;
    public bool $metaColumn = true;

    public function hasOptionalColumn(string $column): bool
    {
        return $column !== 'meta' || $this->metaColumn;
    }
}

/** @param list<string> $skus */
function pwShopOrder(array $skus, int $userId = 7): PwShopOrder
{
    return new PwShopOrder([
        'user_id' => $userId,
        'products' => array_map(static fn (string $sku) => ['product_id' => 1, 'sku' => $sku, 'quantity' => 1], $skus),
        'meta' => ['integration' => ['environment' => 'live']],
    ]);
}

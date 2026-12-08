<?php

use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Purchases\Catalog;
use Elcreator\aPaywall\Purchases\InvalidProductConfig;
use Elcreator\aPaywall\Purchases\OrderPolicy;

it('reads products by SKU in any case and finds them among order SKUs', function (array $levels) {
    $catalog = Catalog::fromConfig(pwProducts($levels), Levels::fromConfig($levels));

    expect(array_keys($catalog->all()))->toBe(['PACK-ALPHA', 'PACK-BETA', 'PACK-LIB', 'RAW-ONE', 'COURSE-X', 'COURSE-Y'])
        ->and($catalog->get(' pack-alpha ')?->files)->toBe(['zip' => 'packs/alpha.zip'])
        ->and($catalog->get('PACK-LIB')?->level)->toBe(Levels::fromConfig($levels)->highest()->code)
        ->and($catalog->get('COURSE-X')?->group)->toBe('Course X readers')
        ->and($catalog->get('RAW-ONE')?->credit)->toBeFalse()
        ->and(array_keys($catalog->forSkus(['raw-one', 'GIFT-25', 'PACK-ALPHA', 'pack-alpha'])))->toBe(['RAW-ONE', 'PACK-ALPHA'])
        ->and($catalog->groupNames())->toBe(['Course X readers', 'Course Y readers'])
        ->and(Catalog::fromConfig(null, Levels::fromConfig($levels))->all())->toBe([]);
})->with(pwLevelSets());

it('lists every problem of the products configuration at once', function () {
    $levels = pwLevelSets()['five levels'][0];

    try {
        Catalog::fromConfig([
            'bad sku!' => ['files' => ['zip' => 'a.zip']],
            'PACK-A' => ['files' => ['zip' => 'a.zip']],
            'pack-a' => ['files' => ['zip' => 'b.zip']],
            'PACK-UP' => ['files' => ['zip' => '../etc/passwd']],
            'PACK-URL' => ['files' => ['zip' => 'https://example.test/a.zip', 'bad key' => 'a.zip']],
            'PACK-WIN' => ['files' => ['zip' => 'packs\\a.zip']],
            'COURSE-LEVEL' => ['group' => 'Pro readers'],
            'PACK-LEVEL' => ['files' => ['zip' => 'a.zip'], 'level' => 'platinum'],
            'EMPTY' => ['label' => 'Nothing'],
            'NOT-A-MAP' => 'x',
        ], Levels::fromConfig($levels));
        $this->fail('No exception.');
    } catch (InvalidProductConfig $e) {
        expect($e->problems)->toHaveCount(10)
            ->and($e->getMessage())->toContain('product "bad sku!"')
            ->toContain('SKU PACK-A is listed twice')
            ->toContain('the path of file "zip" must be relative')
            ->toContain('file key "bad key"')
            ->toContain('group "Pro readers" grants a level')
            ->toContain('level "platinum" is not one of: basic, plus, pro, team, enterprise')
            ->toContain('product "EMPTY": grants nothing')
            ->toContain('product "NOT-A-MAP": must be a map');
    }

    expect(fn () => Catalog::fromConfig('PACK-A', Levels::fromConfig($levels)))->toThrow(InvalidProductConfig::class);
});

it('grants a paid order, revokes an ended or refunded one and waits on anything else', function () {
    $policy = OrderPolicy::fromConfig(['environments' => ['live', 'test', 'staging']]);

    expect($policy->environments)->toBe(['live', 'test'])
        ->and($policy->verdict(pwOrder(1, [], paymentStatus: 3)))->toBe(OrderPolicy::GRANT)
        ->and($policy->verdict(pwOrder(1, [], paymentStatus: 2)))->toBe(OrderPolicy::WAIT)
        ->and($policy->verdict(pwOrder(1, [], paymentStatus: 0)))->toBe(OrderPolicy::WAIT)
        ->and($policy->verdict(pwOrder(1, [], paymentStatus: 6)))->toBe(OrderPolicy::REVOKE)
        ->and($policy->verdict(pwOrder(1, [], paymentStatus: 7)))->toBe(OrderPolicy::REVOKE)
        ->and($policy->verdict(pwOrder(1, [], paymentStatus: 3, status: 9)))->toBe(OrderPolicy::REVOKE)
        ->and($policy->verdict(pwOrder(1, [], paymentStatus: 3, deleted: true)))->toBe(OrderPolicy::REVOKE);
});

it('keeps the example products of the shipped configuration valid', function () {
    $config = require pwPath('config/aPaywall.php');

    expect(Catalog::fromConfig($config['products'], Levels::fromConfig($config['levels']))->all())->toBe([]);
});

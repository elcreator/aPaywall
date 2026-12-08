<?php

use Elcreator\aPaywall\Levels\InvalidLevelConfig;
use Elcreator\aPaywall\Levels\Levels;

function pwProblems(mixed $config): array
{
    try {
        Levels::fromConfig($config);
    } catch (InvalidLevelConfig $e) {
        expect($e->getMessage())->toContain('aPaywall: invalid `levels` configuration');

        return $e->problems;
    }

    return [];
}

it('orders levels by rank, whatever the order in the configuration', function (array $config) {
    $levels = Levels::fromConfig($config);

    expect($levels->codes())->toBe(pwCodes($config))
        ->and($levels->lowest()->code)->toBe(pwCodes($config)[0])
        ->and($levels->highest()->code)->toBe(pwCodes($config)[count($config) - 1]);
})->with(pwLevelSets());

it('compares levels by rank', function (array $config) {
    $levels = Levels::fromConfig($config);
    $codes = pwCodes($config);

    foreach ($codes as $i => $have) {
        foreach ($codes as $j => $need) {
            expect($levels->allows($have, $need))->toBe($i >= $j);
        }
    }
})->with(pwLevelSets());

it('resolves an empty code to the lowest level and an unknown one to the highest', function (array $config) {
    $levels = Levels::fromConfig($config);

    expect($levels->resolve('')->code)->toBe($levels->lowest()->code)
        ->and($levels->resolve(null)->code)->toBe($levels->lowest()->code)
        ->and($levels->resolve('no-such-level')->code)->toBe($levels->highest()->code)
        ->and($levels->resolve(' ' . pwCodes($config)[1] . ' ')->code)->toBe(pwCodes($config)[1]);
})->with(pwLevelSets());

it('takes the highest level the groups grant and ignores other groups', function () {
    $levels = Levels::fromConfig(pwLevelSets()['five levels'][0]);

    expect($levels->forGroupNames([])->code)->toBe('basic')
        ->and($levels->forGroupNames(['Newsletter'])->code)->toBe('basic')
        ->and($levels->forGroupNames(['Plus readers'])->code)->toBe('plus')
        ->and($levels->forGroupNames(['Plus readers', 'Team admins', 'Newsletter'])->code)->toBe('team')
        ->and($levels->forGroupNames(['Enterprise readers', 'Plus readers'])->code)->toBe('enterprise')
        ->and($levels->lowestGrantedBy(['Team readers', 'Pro readers'])?->code)->toBe('pro')
        ->and($levels->lowestGrantedBy(['Newsletter']))->toBeNull()
        ->and($levels->above('pro')?->code)->toBe('team')
        ->and($levels->above('enterprise'))->toBeNull();
});

it('builds the TV options from the configuration', function () {
    expect(Levels::fromConfig(pwLevelSets()['two levels'][0])->tvElements())->toBe('Open==open||Member==member')
        ->and(Levels::fromConfig(pwLevelSets()['five levels'][0])->tvElements())
        ->toBe('Basic==basic||Plus==plus||Pro==pro||Team==team||Enterprise==enterprise');
});

it('accepts levels keyed by code and a single level', function () {
    $levels = Levels::fromConfig([
        'reader' => ['rank' => 0],
        'patron' => ['rank' => '3', 'label' => 'Patron', 'group' => 'Patrons'],
    ]);

    expect($levels->codes())->toBe(['reader', 'patron'])
        ->and($levels->get('reader')->label)->toBe('reader')
        ->and(Levels::fromConfig([['code' => 'everyone', 'rank' => 0]])->codes())->toBe(['everyone']);
});

it('reports every problem of a bad configuration', function () {
    expect(pwProblems([]))->toBe(['`levels` must be a non-empty list of levels'])
        ->and(pwProblems('basic,pro'))->toHaveCount(1);

    $problems = pwProblems([
        ['code' => 'basic', 'rank' => 0],
        ['code' => 'basic', 'rank' => 1, 'group' => 'A'],
        ['code' => 'pro', 'rank' => 1, 'group' => 'B'],
    ]);
    expect($problems)->toBe(['code "basic" is used by more than one level', 'rank 1 is used by more than one level']);

    expect(pwProblems([['code' => 'Basic Level', 'rank' => 0]]))->toContain('level #1: `code` must be a lowercase identifier (letters, digits, `_`, `-`, up to 32)')
        ->and(pwProblems([['code' => 'basic', 'rank' => 'first']]))->toContain('level "basic": `rank` must be an integer')
        ->and(pwProblems([['code' => 'basic', 'rank' => 0], ['code' => 'pro', 'rank' => 1]]))
        ->toBe(['level "pro": every level above the lowest needs an EVO user group'])
        ->and(pwProblems([['code' => 'basic', 'rank' => 0], ['code' => 'pro', 'rank' => 1, 'groups' => ['A', '']]]))
        ->toBe(['level "pro": `group` must be an EVO user group name, `groups` a list of them'])
        ->and(pwProblems([['code' => 'basic', 'rank' => 0], ['code' => 'pro', 'rank' => 1, 'group' => 'A'], ['code' => 'team', 'rank' => 2, 'group' => 'A']]))
        ->toBe(['group "A" is given to both "pro" and "team"'])
        ->and(pwProblems(['not an array']))->toBe(['level #1: must be an array with `code` and `rank`']);
});

it('reports level groups missing from EVO', function () {
    $levels = Levels::fromConfig(pwLevelSets()['five levels'][0]);

    expect($levels->missingGroups(['Plus readers', 'Pro readers', 'Team readers', 'Enterprise readers']))
        ->toBe(['level "team": EVO user group "Team admins" does not exist'])
        ->and($levels->missingGroups(['Plus readers', 'Pro readers', 'Team readers', 'Team admins', 'Enterprise readers']))->toBe([]);
});

it('names no level in the source, the messages or the defaults of snippets', function () {
    $files = array_merge(
        glob(pwPath('src/*.php')) ?: [],
        glob(pwPath('src/*/*.php')) ?: [],
        glob(pwPath('lang/*/*.php')) ?: [],
    );

    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        expect(preg_match('/\b(free|silver|gold)\b/i', (string) file_get_contents($file), $m))
            ->toBe(0, basename($file) . ' names a level: ' . ($m[0] ?? ''));
    }
});

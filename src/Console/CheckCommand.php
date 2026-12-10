<?php

namespace Elcreator\aPaywall\Console;

use Elcreator\aPaywall\Access\MembershipRepository;
use Elcreator\aPaywall\Levels\InvalidLevelConfig;
use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Purchases\Catalog;
use Elcreator\aPaywall\Purchases\InvalidProductConfig;
use Elcreator\aPaywall\Subscriptions\LevelMap;
use Elcreator\aPaywall\Support\Text;
use Elcreator\aPaywall\aPaywallServiceProvider;
use Illuminate\Console\Command;

/** Validates the `levels`, `products` and `subscriptions` configuration, including that every group exists in EVO. */
final class CheckCommand extends Command
{
    protected $signature = 'apaywall:check';

    protected $description = 'Validate the aPaywall levels and products against the EVO user groups';

    public function handle(MembershipRepository $members): int
    {
        $settings = (array) config('cms.settings.' . aPaywallServiceProvider::NAME, []);
        $products = null;

        try {
            $levels = Levels::fromConfig($settings['levels'] ?? null);
            $groups = $members->allGroupNames();
            $problems = $levels->missingGroups($groups);
            array_push($problems, ...LevelMap::problems((array) ($settings['subscriptions'] ?? []), $levels));

            try {
                $products = Catalog::fromConfig($settings['products'] ?? null, $levels);
                $known = array_map('mb_strtolower', $groups);

                foreach ($products->groupNames() as $group) {
                    if (!in_array(mb_strtolower($group), $known, true)) {
                        $problems[] = 'products: EVO user group "' . $group . '" does not exist.';
                    }
                }
            } catch (InvalidProductConfig $e) {
                array_push($problems, ...$e->problems);
            }
        } catch (InvalidLevelConfig $e) {
            $problems = $e->problems;
        }

        if ($problems !== []) {
            $this->error(Text::get('check_failed'));
            foreach ($problems as $problem) {
                $this->line(' - ' . $problem);
            }

            return self::FAILURE;
        }

        $this->info(Text::get('check_ok', ['count' => count($levels->all()), 'levels' => implode(' < ', $levels->codes())]));
        $this->info(Text::get('check_products', ['count' => count($products?->all() ?? [])]));

        return self::SUCCESS;
    }
}

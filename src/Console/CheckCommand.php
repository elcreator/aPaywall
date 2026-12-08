<?php

namespace Elcreator\aPaywall\Console;

use Elcreator\aPaywall\Access\MembershipRepository;
use Elcreator\aPaywall\Levels\InvalidLevelConfig;
use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Support\Text;
use Elcreator\aPaywall\aPaywallServiceProvider;
use Illuminate\Console\Command;

/** Validates the `levels` configuration, including that every group exists in EVO. */
final class CheckCommand extends Command
{
    protected $signature = 'apaywall:check';

    protected $description = 'Validate the aPaywall levels against the EVO user groups';

    public function handle(MembershipRepository $members): int
    {
        try {
            $levels = Levels::fromConfig(config('cms.settings.' . aPaywallServiceProvider::NAME . '.levels'));
            $problems = $levels->missingGroups($members->allGroupNames());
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

        return self::SUCCESS;
    }
}

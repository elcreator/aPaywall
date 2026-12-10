<?php

namespace Elcreator\aPaywall\Console;

use Elcreator\aPaywall\Paywall;
use Elcreator\aPaywall\Purchases\MissingGroup;
use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Elcreator\aPaywall\Support\Text;
use Illuminate\Console\Command;

/** Shows a user's level and its sources, gives or takes a manual level with a reason, or re-syncs the groups. */
final class LevelCommand extends Command
{
    protected $signature = 'apaywall:level
        {user : web user id}
        {level? : level code to give by hand}
        {--reason= : why (required to give or take a manual level)}
        {--revoke : take the manual level back}
        {--sync : bring the level groups in line with the sources}';

    protected $description = 'Show, give or take a reader\'s level by hand (comp, press), with a reason';

    public function handle(LevelGrants $grants, Paywall $paywall): int
    {
        $user = (int) $this->argument('user');
        $level = $this->argument('level');
        $reason = trim((string) $this->option('reason'));

        try {
            if ($this->option('sync')) {
                $grants->sync($user);
                $this->info(Text::get('level_synced', ['id' => $user]));

                foreach ($grants->missingGroups() as $group) {
                    $this->warn(Text::get('level_group_missing', ['group' => $group]));
                }
            } elseif ($level !== null || $this->option('revoke')) {
                if ($reason === '') {
                    $this->error(Text::get('level_reason_required'));

                    return self::FAILURE;
                }

                $grants->manual($user, $this->option('revoke') ? null : (string) $level, $reason, 'cli');
                $this->info(Text::get($this->option('revoke') ? 'level_revoked' : 'level_given', ['id' => $user, 'level' => (string) $level]));
            }
        } catch (\InvalidArgumentException|MissingGroup $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $paywall->forget();
        $this->line(Text::get('level_shown', ['id' => $user, 'level' => $paywall->level($user)]));

        foreach ($grants->sources($user) as $source) {
            $this->line(' - ' . $source['source'] . ($source['ref'] === '' ? '' : ':' . $source['ref']) . ' ' . ($source['level'] ?? '-')
                . ($source['past_due'] ? ' past_due' : '') . ($source['note'] === '' ? '' : ' (' . $source['note'] . ')'));
        }

        return self::SUCCESS;
    }
}

<?php

namespace Elcreator\aPaywall\Console;

use Elcreator\aPaywall\Access\AccessRevision;
use Elcreator\aPaywall\Support\Text;
use Illuminate\Console\Command;

/** Raises a user's (or everyone's) access revision after groups were changed behind EVO's back. */
final class BumpCommand extends Command
{
    protected $signature = 'apaywall:bump {user? : web user id; omit for every user}';

    protected $description = 'Make signed-in readers reload their groups on their next request';

    public function handle(AccessRevision $revisions): int
    {
        $user = $this->argument('user');

        if ($user === null) {
            $revisions->bumpAll();
            $this->info(Text::get('bumped_all'));

            return self::SUCCESS;
        }

        $revisions->bump((int) $user);
        $this->info(Text::get('bumped', ['id' => (int) $user]));

        return self::SUCCESS;
    }
}

<?php

namespace Elcreator\aPaywall\Console;

use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Support\Text;
use Elcreator\aPaywall\Support\TvSync;
use Illuminate\Console\Command;

/** Creates or updates the access level TV from the configured levels. */
final class TvCommand extends Command
{
    protected $signature = 'apaywall:tv {--template=* : template id to give the TV (repeatable)}';

    protected $description = 'Create or update the aPaywall access level TV from the configured levels';

    public function handle(Levels $levels, TvSync $sync): int
    {
        $name = (string) config('cms.settings.aPaywall.tv', 'access_level');
        $id = $sync->sync($levels, $name, Text::get('tv_caption'), Text::get('tv_description'), array_map('intval', (array) $this->option('template')));

        $this->info(Text::get('tv_synced', ['name' => $name, 'id' => $id, 'levels' => implode(', ', $levels->codes())]));

        return self::SUCCESS;
    }
}

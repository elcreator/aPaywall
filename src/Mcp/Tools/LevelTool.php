<?php

namespace Elcreator\aPaywall\Mcp\Tools;

use Elcreator\aPaywall\Mcp\Operations;
use Elcreator\aPaywall\Mcp\PaywallTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('paywall.level')]
#[Description('Read-only. A web user\'s access level and where it comes from: the level and its label, the level groups the user is in (and which of them aPaywall added), and every source (subscription per environment with its revision, past_due flag and access end; manual with its reason and the manager who gave it), plus the download credit balance and the credits taken back after refunds (asked, proposed, taken back). The e-mail is masked (j***@e***.com). Takes the web user id, never an e-mail.')]
#[IsReadOnly]
class LevelTool extends PaywallTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->level($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'user' => $schema->integer()->min(1)->description('Web user id, such as 7')->required(),
        ];
    }
}

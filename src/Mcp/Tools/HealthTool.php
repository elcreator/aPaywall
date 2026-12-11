<?php

namespace Elcreator\aPaywall\Mcp\Tools;

use Elcreator\aPaywall\Mcp\Operations;
use Elcreator\aPaywall\Mcp\PaywallTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('paywall.health')]
#[Description('Read-only. aPaywall at a glance: version, whether its tables exist, configuration problems (levels, missing EVO groups, subscription level and plan mappings that name no level), members per level, level sources by kind with how many are past due, and the aFina membership consumers registered per environment.')]
#[IsReadOnly]
class HealthTool extends PaywallTool
{
    protected function run(Operations $operations, array $args): array
    {
        return $operations->health($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}

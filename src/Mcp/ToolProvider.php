<?php

namespace Elcreator\aPaywall\Mcp;

use Elcreator\aPaywall\aPaywallServiceProvider;
use EvolutionCMS\eMCP\Contracts\ToolProvider as Contract;
use Illuminate\Container\Container;

/**
 * Offers aPaywall to AI agents through eMCP (evolution-cms/emcp), read-only. A soft dependency on
 * eMCP and on aFina's admin and MCP layer: the service provider registers this class only when both
 * are installed, so nothing under Mcp is loaded on a site without them.
 */
final class ToolProvider implements Contract
{
    public const TOOLS = [Tools\LevelTool::class, Tools\HealthTool::class];

    public function server(): string
    {
        $app = Container::getInstance();

        return $app->bound('config') ? (string) $app['config']->get('cms.settings.' . aPaywallServiceProvider::NAME . '.mcp.server', 'content') : 'content';
    }

    public function tools(): array
    {
        return self::TOOLS;
    }
}

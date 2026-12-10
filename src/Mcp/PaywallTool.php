<?php

namespace Elcreator\aPaywall\Mcp;

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\HasDefinitionRevision;
use EvolutionCMS\eMCP\Contracts\RequiresPermission;
use Illuminate\Container\Container;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * An aPaywall MCP tool: one read of {@see Operations} for the manager eMCP runs the call as.
 * RequiresPermission is eMCP's entry gate (aFina's afina_view); Operations checks it again. A
 * refusal is a ToolError result, as aFina's tools answer.
 */
abstract class PaywallTool extends Tool implements RequiresPermission, HasDefinitionRevision
{
    protected const PERMISSION = Permissions::VIEW;

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws \Elcreator\aFina\Admin\AdminFailure
     */
    abstract protected function run(Operations $operations, array $args): array;

    public function handle(Request $request): Response|ResponseFactory
    {
        return AfinaTool::respond(fn () => $this->run(self::operations(), $request->all()));
    }

    public static function operations(): Operations
    {
        return new Operations(Container::getInstance(), Access::current(Access::MCP));
    }

    public static function permission(): string|array
    {
        return static::PERMISSION;
    }

    public function definitionRevision(): string
    {
        return Operations::revision();
    }
}

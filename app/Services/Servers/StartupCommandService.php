<?php

namespace Pterodactyl\Services\Servers;

use Pterodactyl\Models\Server;

class StartupCommandService
{
    /**
     * Generates a startup command for a given server instance.
     */
    public function handle(Server $server, bool $hideAllValues = false): string
    {
        return $this->render($server, $hideAllValues, false);
    }

    /** Execution-only renderer for the authenticated daemon configuration. */
    public function forDaemon(Server $server): string
    {
        return $this->render($server, false, true);
    }

    private function render(Server $server, bool $hideAllValues, bool $forDaemon): string
    {
        $find = [
            '{{SERVER_MEMORY}}',
            '{{SERVER_IP}}',
            '{{SERVER_PORT}}',
            '{{SERVER_UUID}}',
            '{{SERVER_NAME}}',
            '{{SERVER_CPU}}'
        ];
        
        $replace = [
            $server->memory,
            $server->allocation->ip,
            $server->allocation->port,
            $server->uuid,
            $server->name,
            $server->cpu
        ];

        foreach ($server->variables as $variable) {
            $find[] = '{{' . $variable->env_variable . '}}';
            $replace[] = ($forDaemon || ($variable->user_viewable && !$hideAllValues)) ? ($variable->server_value ?? $variable->default_value) : '[hidden]';
        }

        return str_replace($find, $replace, $server->startup);
    }
}

<?php

namespace Pterodactyl\Tests\Unit\Services\Servers;

use Mockery;
use Illuminate\Http\Request;
use Pterodactyl\Models\{Allocation, Egg, EggVariable, Node, Permission, Server, User};
use Pterodactyl\Services\Servers\{EnvironmentService, ServerConfigurationStructureService, StartupCommandService};
use Pterodactyl\Tests\TestCase;
use Pterodactyl\Transformers\Api\Client\ServerTransformer;

#[\PHPUnit\Framework\Attributes\Group('jovian')]
class StartupVisibilityTest extends TestCase
{
    private function server(?string $hiddenValue = 'real-fixture-value'): Server
    {
        $server = new Server();
        $server->forceFill(['id' => 1, 'owner_id' => 7, 'node_id' => 1,
            'uuid' => '11111111-1111-4111-8111-111111111111', 'name' => 'Fixture',
            'memory' => 512, 'cpu' => 100, 'overhead_memory' => 0,
            'startup' => 'game --hidden="{{HIDDEN}}" --public={{PUBLIC}} --memory={{SERVER_MEMORY}}']);
        $allocation = (new Allocation())->forceFill(['id' => 1, 'node_id' => 1, 'ip' => '127.0.0.1', 'port' => 25565]);
        $server->setRelation('allocation', $allocation);
        $server->setRelation('allocations', collect([$allocation]));
        $server->setRelation('mounts', collect());
        $server->setRelation('transfer', null);
        $server->setRelation('node', (new Node())->forceFill(['name' => 'Fixture node', 'fqdn' => 'node.example.invalid', 'maintenance_mode' => false]));
        $server->setRelation('egg', (new Egg())->forceFill(['uuid' => 'egg-fixture', 'config_from' => null, 'features' => [], 'file_denylist' => []]));
        $server->setRelation('variables', collect([
            (new EggVariable())->forceFill(['env_variable' => 'HIDDEN', 'default_value' => 'default-fixture', 'server_value' => $hiddenValue, 'user_viewable' => false]),
            (new EggVariable())->forceFill(['env_variable' => 'PUBLIC', 'default_value' => 'public-default', 'server_value' => 'public-override', 'user_viewable' => true]),
        ]));

        return $server;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hiddenValues')]
    public function test_daemon_values_preserve_override_default_empty_and_zero(?string $value, string $expected): void
    {
        $server = $this->server($value);
        $service = new StartupCommandService();
        $this->assertSame('game --hidden="' . $expected . '" --public=public-override --memory=512', $service->forDaemon($server));
        $this->assertSame('game --hidden="[hidden]" --public=public-override --memory=512', $service->handle($server));
        $this->assertSame('game --hidden="[hidden]" --public=[hidden] --memory=512', $service->handle($server, true));
    }

    public static function hiddenValues(): array
    {
        return [['override-fixture', 'override-fixture'], [null, 'default-fixture'], ['', ''], ['0', '0']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('startupReadPermissions')]
    public function test_actual_daemon_and_client_transformer_paths_stay_separate(bool $canRead): void
    {
        $server = $this->server();
        $renderer = new StartupCommandService();
        $this->app->instance(StartupCommandService::class, $renderer);
        $environment = $this->createMock(EnvironmentService::class);
        $environment->method('handle')->with($server)->willReturn(['HIDDEN' => 'real-fixture-value']);
        $daemon = (new ServerConfigurationStructureService($environment, $renderer))->handle($server);
        $this->assertStringContainsString('--hidden="real-fixture-value"', $daemon['invocation']);
        $this->assertSame('real-fixture-value', $daemon['environment']['HIDDEN']);

        $user = Mockery::mock(User::class)->makePartial();
        $user->forceFill(['id' => 7]);
        $user->shouldReceive('can')->with(Permission::ACTION_STARTUP_READ, $server)->andReturn($canRead);
        $request = Request::create('/fixture');
        $request->setUserResolver(fn () => $user);
        $client = (new ServerTransformer())->setRequest($request);
        $view = $client->transform($server);
        $this->assertStringContainsString('--hidden="[hidden]"', $view['invocation']);
        $this->assertStringNotContainsString('real-fixture-value', json_encode($view));
        $variables = $client->includeVariables($server);
        if ($canRead) {
            $this->assertSame(['PUBLIC'], $variables->getData()->pluck('env_variable')->values()->all());
        } else {
            $this->assertInstanceOf(\League\Fractal\Resource\NullResource::class, $variables);
        }
    }

    public static function startupReadPermissions(): array
    {
        return [[true], [false]];
    }
}

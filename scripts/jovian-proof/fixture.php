<?php
// Disposable docker3 only. Emit booleans/statuses; never model/configuration dumps.
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Pterodactyl\Models\{User, Server, EggVariable, ServerVariable, ElytraJob};
use Pterodactyl\Services\Servers\ServerConfigurationStructureService;
use Pterodactyl\Services\Elytra\ElytraJobService;
if (getenv('APP_ENV') !== 'local' || getenv('DB_HOST') !== 'panel-db') {
    throw new RuntimeException('DISPOSABLE_PANEL_REQUIRED');
}
$path = '/staging-state/jovian-proof';
$mode = getenv('PROOF_PHASE');
if ($mode === 'setup') {
    $server = Server::where('uuid', getenv('PROOF_SERVER_UUID'))->sole();
    $customer = User::forceCreate(['email' => 'panel-proof@example.invalid',
        'uuid' => (string) Illuminate\Support\Str::uuid(), 'username' => 'panel-proof',
        'name_first' => 'Disposable', 'name_last' => 'Proof', 'root_admin' => false,
        'password' => bcrypt(getenv('STAGING_ADMIN_PASSWORD')), 'language' => 'en']);
    if (!str_starts_with($server->startup, 'java ')) throw new RuntimeException('JAVA_REQUIRED');
    $server->owner_id = $customer->id;
    $server->startup = 'java -Djovian.hidden.probe={{JOVIAN_HIDDEN_PROBE}} ' . substr($server->startup, 5);
    $server->backup_limit = 3;
    $server->save();
    // This marker is a non-secret fixture, never a real credential.
    $variable = EggVariable::forceCreate(['egg_id' => $server->egg_id,
        'name' => 'Hidden native proof', 'description' => 'Disposable non-secret marker',
        'env_variable' => 'JOVIAN_HIDDEN_PROBE', 'default_value' => 'default-fixture',
        'user_viewable' => false, 'user_editable' => false, 'rules' => 'required|string']);
    ServerVariable::forceCreate(['server_id' => $server->id, 'variable_id' => $variable->id,
        'variable_value' => 'jovian-runtime-only-fixture']);
    // A fixture DB edit must be synchronized before exercising real power controls.
    app(Pterodactyl\Repositories\Elytra\DaemonServerRepository::class)->setServer($server->fresh())->sync();
    $result = ['serverUuid' => $server->uuid, 'serverIdentifier' => $server->uuidShort,
        'customerIsAdmin' => (bool) $customer->root_admin];
} elseif ($mode === 'configuration') {
    $fixture = json_decode(file_get_contents($path . '/setup.json'), true, 512, JSON_THROW_ON_ERROR);
    $server = Server::where('uuid', $fixture['serverUuid'])->sole();
    $config = app(ServerConfigurationStructureService::class)->handle($server);
    $result = ['invocationHasRealOverride' => str_contains($config['invocation'], '-Djovian.hidden.probe=jovian-runtime-only-fixture'),
        'invocationIsMasked' => str_contains($config['invocation'], '-Djovian.hidden.probe=[hidden]'),
        'environmentHasRealOverride' => ($config['environment']['JOVIAN_HIDDEN_PROBE'] ?? null) === 'jovian-runtime-only-fixture'];
    if (!$result['invocationHasRealOverride'] || $result['invocationIsMasked'] || !$result['environmentHasRealOverride']) throw new RuntimeException('DAEMON_VALUE_FAILED');
} elseif (in_array($mode, ['file-before', 'file-after'], true)) {
    $fixture = json_decode(file_get_contents($path . '/setup.json'), true, 512, JSON_THROW_ON_ERROR);
    $server = Server::where('uuid', $fixture['serverUuid'])->sole();
    $files = app(Pterodactyl\Repositories\Elytra\DaemonFileRepository::class)->setServer($server);
    $marker = $mode === 'file-before' ? '# jovian-proof-before-backup' : '# jovian-proof-after-backup';
    $files->putContent('/jovian-proof.txt', $marker . "\n");
    if ($files->getContent('/jovian-proof.txt', 1024) !== $marker . "\n") throw new RuntimeException('MARKER_FIXTURE_FAILED');
    $result = ['nonSecretFixtureWritten' => true, 'phase' => $mode];
} elseif ($mode === 'late-update') {
    $fixture = json_decode(file_get_contents($path . '/setup.json'), true, 512, JSON_THROW_ON_ERROR);
    $restore = json_decode(file_get_contents($path . '/restore-private.json'), true, 512, JSON_THROW_ON_ERROR);
    $server = Server::where('uuid', $fixture['serverUuid'])->sole();
    $job = ElytraJob::where('uuid', $restore['jobId'])->where('server_id', $server->id)->sole();
    if ($job->status !== 'completed' || $job->job_type !== 'backup_restore' || !$job->completed_at || !$job->elytra_job_id) throw new RuntimeException('REAL_COMPLETED_RESTORE_REQUIRED');
    $before = $job->getRawOriginal();
    foreach (['running', 'pending'] as $status) {
        app(ElytraJobService::class)->updateJobStatus($job->elytra_job_id, ['status' => $status, 'progress' => 1, 'message' => 'deliberate late native probe']);
        $job->refresh();
        if ($before !== $job->getRawOriginal()) throw new RuntimeException('TERMINAL_JOB_CHANGED');
    }
    $result = ['realRestoreStatus' => $job->status, 'hasCompletedAt' => true,
        'lateRunningIgnored' => true, 'latePendingIgnored' => true,
        'entireJobRowUnchanged' => true, 'injection' => 'service entry point, after real UI restore'];
} else throw new RuntimeException('UNKNOWN_PROOF_PHASE');
file_put_contents($path . '/' . $mode . '.json', json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
echo "JOVIAN_PROOF_STEP_COMPLETE\n";

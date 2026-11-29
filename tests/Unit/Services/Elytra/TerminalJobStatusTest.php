<?php

namespace Pterodactyl\Tests\Unit\Services\Elytra;

use Mockery;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Log, Schema};
use Pterodactyl\Repositories\Elytra\ElytraRepository;
use Pterodactyl\Services\Elytra\ElytraJobService;
use Pterodactyl\Services\Elytra\Jobs\BackupJob;
use Pterodactyl\Tests\TestCase;

#[\PHPUnit\Framework\Attributes\Group('jovian')]
class TerminalJobStatusTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();
        config()->set('database.connections.job_fixture', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        config()->set('database.default', 'job_fixture');
        Schema::create('servers', function (Blueprint $table) { $table->id(); });
        Schema::create('elytra_jobs', function (Blueprint $table) {
            $table->id(); $table->string('uuid'); $table->integer('server_id');
            $table->string('elytra_job_id'); $table->string('job_type'); $table->string('status');
            $table->integer('progress'); $table->text('status_message')->nullable();
            $table->text('error_message')->nullable(); $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
        Log::spy();
    }

    protected function tearDown(): void
    {
        DB::purge('job_fixture');
        parent::tearDown();
    }

    private function service(bool $callsHandler): ElytraJobService
    {
        $handler = Mockery::mock(BackupJob::class);
        $handler->shouldReceive('getSupportedJobTypes')->andReturn(['backup_restore']);
        if ($callsHandler) $handler->shouldReceive('processStatusUpdate')->once();
        else $handler->shouldNotReceive('processStatusUpdate');
        $this->app->instance(BackupJob::class, $handler);

        return new ElytraJobService(Mockery::mock(ElytraRepository::class));
    }

    private function insertJob(string $status): void
    {
        DB::table('elytra_jobs')->insert(['uuid' => 'job-fixture', 'server_id' => 1,
            'elytra_job_id' => 'daemon-fixture', 'job_type' => 'backup_restore', 'status' => $status,
            'progress' => 100, 'status_message' => 'retained result', 'error_message' => 'retained error',
            'completed_at' => '2026-11-28 00:00:00', 'created_at' => '2026-11-28 00:00:00', 'updated_at' => '2026-11-28 00:00:00']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('backwardUpdates')]
    public function test_terminal_result_is_not_overwritten_by_late_progress(string $current, string $incoming): void
    {
        $this->insertJob($current);
        $before = DB::table('elytra_jobs')->first();
        $this->service(false)->updateJobStatus('daemon-fixture', ['status' => $incoming, 'progress' => 1, 'message' => 'late progress']);
        $this->assertEquals($before, DB::table('elytra_jobs')->first());
    }

    public static function backwardUpdates(): array
    {
        return [['completed', 'running'], ['completed', 'pending'], ['failed', 'running'], ['failed', 'pending']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('allowedUpdates')]
    public function test_normal_and_terminal_updates_keep_existing_behavior(string $current, string $incoming): void
    {
        $this->insertJob($current);
        $this->service(in_array($incoming, ['completed', 'failed'], true))->updateJobStatus('daemon-fixture', ['status' => $incoming, 'progress' => 75]);
        $row = DB::table('elytra_jobs')->first();
        $this->assertSame($incoming, $row->status);
        $this->assertSame(75, $row->progress);
    }

    public static function allowedUpdates(): array
    {
        return [['pending', 'running'], ['running', 'completed'], ['running', 'failed'], ['completed', 'completed']];
    }
}

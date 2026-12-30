<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Unit\Embedded;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlow\Embedded\ArrayTenantStamp;
use Padosoft\LaravelFlow\Exceptions\PersistenceUnavailableException;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\LaravelFlowServiceProvider;
use Padosoft\LaravelFlow\Models\FlowRunRecord;
use Padosoft\LaravelFlowConnect\Contracts\DedupStore;
use Padosoft\LaravelFlowConnect\Contracts\SystemTriggerRepository;
use Padosoft\LaravelFlowConnect\Contracts\TriggerGate;
use Padosoft\LaravelFlowConnect\Contracts\TriggerRepository;
use Padosoft\LaravelFlowConnect\LaravelFlowConnectServiceProvider;
use Padosoft\LaravelFlowConnect\Schedule\ScheduledTriggerRunner;
use Padosoft\LaravelFlowConnect\Support\EmbeddedScheduleGuard;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Nodes\EchoNode;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\InMemoryDedupStore;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\InMemorySystemTriggerRepository;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\InMemoryTriggerRepository;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\ScriptedTriggerGate;
use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\Triggers\TriggerTypes;
use PHPUnit\Framework\Attributes\Group;

#[Group('pgsql')]
final class EmbeddedPostgresRlsTest extends TestCase
{
    private InMemorySystemTriggerRepository $system;

    protected function getPackageProviders($app): array
    {
        return [LaravelFlowServiceProvider::class, LaravelFlowConnectServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $base = [
            'driver' => 'pgsql',
            'host' => env('LARAVEL_FLOW_CONNECT_PG_HOST', '127.0.0.1'),
            'port' => env('LARAVEL_FLOW_CONNECT_PG_PORT', '5432'),
            'database' => env('LARAVEL_FLOW_CONNECT_PG_DATABASE', 'flow_test'),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ];
        $app['config']->set('database.default', 'pgsql');
        $app['config']->set('database.connections.pgsql', $base + [
            'username' => env('LARAVEL_FLOW_CONNECT_PG_APP_USER', 'flow_app'),
            'password' => env('LARAVEL_FLOW_CONNECT_PG_APP_PASSWORD', 'flow_app'),
        ]);
        $app['config']->set('database.connections.flow_system', $base + [
            'username' => env('LARAVEL_FLOW_CONNECT_PG_SYSTEM_USER', 'flow_system'),
            'password' => env('LARAVEL_FLOW_CONNECT_PG_SYSTEM_PASSWORD', 'flow_system'),
        ]);
        $app['config']->set('database.connections.flow_owner', $base + [
            'username' => env('LARAVEL_FLOW_CONNECT_PG_OWNER_USER', 'flow'),
            'password' => env('LARAVEL_FLOW_CONNECT_PG_OWNER_PASSWORD', 'flow'),
        ]);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.persistence.mode', 'embedded');
        $app['config']->set('laravel-flow.default_storage', 'pgsql');
        $app['config']->set('laravel-flow.nodes.handlers', [EchoNode::class]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__, 3).'/vendor/padosoft/laravel-flow/database/migrations');
    }

    protected function setUp(): void
    {
        if ((string) env('LARAVEL_FLOW_CONNECT_PGSQL') !== '1') {
            $this->markTestSkipped('PostgreSQL RLS tests run only with LARAVEL_FLOW_CONNECT_PGSQL=1.');
        }

        parent::setUp();

        $this->system = new InMemorySystemTriggerRepository;
        $this->app->instance(TriggerRepository::class, new InMemoryTriggerRepository);
        $this->app->instance(TriggerGate::class, new ScriptedTriggerGate);
        $this->app->instance(DedupStore::class, new InMemoryDedupStore);

        $stamp = $this->app->make(TenantStamp::class);
        $this->app->instance(ExecutionContextResolver::class, new class($stamp) implements ExecutionContextResolver
        {
            public function __construct(private readonly TenantStamp $stamp) {}

            public function capture(): array
            {
                $tenant = $this->stamp->tenantId();

                return $tenant === null ? [] : ['tenant' => $tenant, 'org_id' => $tenant];
            }

            public function restore(array $context, Closure $callback): mixed
            {
                $tenant = isset($context['tenant']) && is_string($context['tenant']) ? $context['tenant'] : null;
                $previous = $this->stamp instanceof ArrayTenantStamp ? $this->stamp->tenantId() : null;

                if ($this->stamp instanceof ArrayTenantStamp) {
                    $this->stamp->setTenantId($tenant);
                }

                try {
                    return DB::connection('pgsql')->transaction(function () use ($callback, $tenant): mixed {
                        if ($tenant !== null) {
                            DB::connection('pgsql')->statement("SET LOCAL app.org_id = '".$tenant."'");
                        }

                        return $callback();
                    });
                } finally {
                    if ($this->stamp instanceof ArrayTenantStamp) {
                        $this->stamp->setTenantId($previous);
                    }
                }
            }
        });

        $this->secureTables();
        DB::connection('flow_owner')->statement('TRUNCATE flow_run_nodes, flow_runs, flow_definitions CASCADE');
        $this->publish('automazione-1');
    }

    protected function tearDown(): void
    {
        if ((string) env('LARAVEL_FLOW_CONNECT_PGSQL') === '1' && isset($this->app)) {
            foreach (['flow_runs', 'flow_run_nodes'] as $table) {
                DB::connection('flow_owner')->statement("DROP POLICY IF EXISTS {$table}_tenant ON {$table}");
                DB::connection('flow_owner')->statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
                DB::connection('flow_owner')->statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
            }
        }

        parent::tearDown();
    }

    public function test_rls_without_system_connection_fails_the_guard(): void
    {
        config(['laravel-flow.embedded.system_connection' => null]);

        $this->expectException(PersistenceUnavailableException::class);
        $this->expectExceptionMessage('system_connection');

        EmbeddedScheduleGuard::assertCanListBindings();
    }

    public function test_system_connection_without_bypassrls_fails_the_guard(): void
    {
        config(['laravel-flow.embedded.system_connection' => 'pgsql']);

        $this->expectException(PersistenceUnavailableException::class);
        $this->expectExceptionMessage('BYPASSRLS');

        EmbeddedScheduleGuard::assertCanListBindings();
    }

    public function test_system_connection_without_system_repository_fails_the_runner(): void
    {
        config(['laravel-flow.embedded.system_connection' => 'flow_system']);

        $this->expectException(PersistenceUnavailableException::class);
        $this->expectExceptionMessage('SystemTriggerRepository');

        $this->app->make(ScheduledTriggerRunner::class)->run(
            new DateTimeImmutable('2026-01-14 08:31', new DateTimeZone('UTC')),
        );
    }

    public function test_scheduler_lists_through_the_system_repository_and_starts_the_tenant_run(): void
    {
        config(['laravel-flow.embedded.system_connection' => 'flow_system']);
        $this->app->instance(SystemTriggerRepository::class, $this->system);
        $this->system->add(TriggerTypes::SCHEDULE, new TriggerBinding('orario-1', 'automazione-1', null, [
            'calendar' => ['frequency' => 'daily', 'time' => '08:30', 'timezone' => 'UTC'],
            'context' => ['tenant' => 'acme'],
        ]));

        $report = $this->app->make(ScheduledTriggerRunner::class)->run(
            new DateTimeImmutable('2026-01-14 08:31', new DateTimeZone('UTC')),
        );

        $this->assertSame(1, $report->count('dispatched'));
        $this->assertSame(1, $this->system->calls);

        $org = DB::connection('pgsql')->transaction(function (): ?string {
            DB::connection('pgsql')->statement("SET LOCAL app.org_id = 'acme'");

            return FlowRunRecord::query()->value('org_id');
        });
        $this->assertSame('acme', $org);
    }

    public function test_host_declared_row_security_requires_system_connection(): void
    {
        foreach (['flow_runs', 'flow_run_nodes'] as $table) {
            DB::connection('flow_owner')->statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
        }

        config([
            'laravel-flow-connect.embedded.row_security' => true,
            'laravel-flow.embedded.system_connection' => null,
        ]);

        $this->expectException(PersistenceUnavailableException::class);
        EmbeddedScheduleGuard::assertCanListBindings();
    }

    private function secureTables(): void
    {
        $owner = DB::connection('flow_owner');

        foreach (['flow_runs', 'flow_run_nodes', 'flow_definitions', 'flow_audit'] as $table) {
            $owner->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO flow_app");
            $owner->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO flow_system");
        }

        foreach (['flow_runs', 'flow_run_nodes'] as $table) {
            $owner->statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            $owner->statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            $owner->statement("DROP POLICY IF EXISTS {$table}_tenant ON {$table}");
            $owner->statement("CREATE POLICY {$table}_tenant ON {$table} USING (org_id = current_setting('app.org_id', true)) WITH CHECK (org_id = current_setting('app.org_id', true))");
        }
    }

    private function publish(string $name): void
    {
        $this->app->make(TenantStamp::class)->setTenantId('acme');
        DB::connection('pgsql')->transaction(function () use ($name): void {
            DB::connection('pgsql')->statement("SET LOCAL app.org_id = 'acme'");
            $definitions = $this->app->make(DefinitionRepository::class);
            $draft = $definitions->createDraft($name, new GraphDefinition([new GraphNode('a', 'test.echo', ['in' => ['def' => $name]])], []));
            $definitions->publish($name, $draft->version);
        });
        $this->app->make(TenantStamp::class)->setTenantId(null);
    }
}

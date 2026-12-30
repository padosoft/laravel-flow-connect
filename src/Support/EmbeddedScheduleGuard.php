<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Support;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Exceptions\PersistenceUnavailableException;
use Padosoft\LaravelFlowConnect\Contracts\SystemTriggerRepository;

/**
 * Refuses a silent empty sweep: in embedded mode under PostgreSQL row
 * security, `flow-connect:run-schedules` must use a BYPASSRLS connection,
 * the same rule core applies to `flow:resume-due-timers`.
 *
 * @internal
 */
final class EmbeddedScheduleGuard
{
    public static function assertCanListBindings(?ConfigRepository $config = null): void
    {
        $config ??= app(ConfigRepository::class);

        if (! self::isEmbedded($config)) {
            return;
        }

        $store = $config->get('laravel-flow.default_storage');
        $store = is_string($store) && $store !== '' ? $store : null;

        $system = $config->get('laravel-flow.embedded.system_connection');
        $system = is_string($system) && $system !== '' ? $system : null;
        $rls = self::rowSecurityRequiresSystemConnection($store) || self::hostDeclaresRowSecurity($config);

        if ($rls && $system === null) {
            throw new PersistenceUnavailableException(
                'Embedded schedule sweep cannot see tenant rows under PostgreSQL row security without laravel-flow.embedded.system_connection. Configure a Laravel connection whose role has BYPASSRLS.',
            );
        }

        if ($system !== null && ! self::roleBypassesRowSecurity($system)) {
            throw new PersistenceUnavailableException(
                'laravel-flow.embedded.system_connection must use a PostgreSQL role with BYPASSRLS.',
            );
        }

        if ($system !== null && ! app()->bound(SystemTriggerRepository::class)) {
            throw new PersistenceUnavailableException(
                'Embedded schedule sweep has laravel-flow.embedded.system_connection but no Padosoft\LaravelFlowConnect\Contracts\SystemTriggerRepository binding. Bind a repository that lists schedule bindings across tenants.',
            );
        }
    }

    public static function hostDeclaresRowSecurity(?ConfigRepository $config = null): bool
    {
        $config ??= app(ConfigRepository::class);

        return (bool) $config->get('laravel-flow-connect.embedded.row_security', false);
    }

    public static function isEmbedded(?ConfigRepository $config = null): bool
    {
        $config ??= app(ConfigRepository::class);
        $mode = $config->get('laravel-flow.persistence.mode', 'owned');

        return is_string($mode) && strtolower($mode) === 'embedded';
    }

    private static function rowSecurityRequiresSystemConnection(?string $connection): bool
    {
        $db = DB::connection($connection);

        if ($db->getDriverName() !== 'pgsql') {
            return false;
        }

        $rows = $db->select(
            "select c.relrowsecurity, c.relforcerowsecurity
             from pg_class c
             join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = current_schema()
               and c.relname in ('flow_runs', 'flow_run_nodes')",
        );

        foreach ($rows as $row) {
            if ((bool) ($row->relrowsecurity ?? false) || (bool) ($row->relforcerowsecurity ?? false)) {
                return true;
            }
        }

        return false;
    }

    private static function roleBypassesRowSecurity(string $connection): bool
    {
        $db = DB::connection($connection);

        if ($db->getDriverName() !== 'pgsql') {
            return true;
        }

        $row = $db->selectOne('select rolbypassrls, rolsuper from pg_roles where rolname = current_user');

        return (bool) ($row->rolbypassrls ?? false) || (bool) ($row->rolsuper ?? false);
    }
}

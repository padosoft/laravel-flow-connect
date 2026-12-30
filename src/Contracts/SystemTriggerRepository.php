<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Contracts;

use Padosoft\LaravelFlowConnect\TriggerBinding;

/**
 * Cross-tenant listing used by the system schedule sweeper in embedded mode.
 *
 * {@see TriggerRepository::bindingsFor()} stays tenant-scoped. Under PostgreSQL
 * row security the application role sees no rows without a tenant, so the
 * sweeper reads through this contract — typically on
 * `laravel-flow.embedded.system_connection`, whose role has `BYPASSRLS`.
 * Each returned binding must carry `config['context']` so the dispatcher can
 * restore that tenant before starting the run.
 *
 * @api
 */
interface SystemTriggerRepository
{
    /**
     * @return iterable<TriggerBinding>
     */
    public function bindingsForSystem(string $triggerType): iterable;
}

<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Triggers;

/**
 * Trigger types the package itself knows how to fire: a manual request and a
 * calendar schedule stored in the host's database.
 *
 * @api
 */
final class TriggerTypes
{
    public const REQUEST = 'richiesta';

    public const SCHEDULE = 'orario';

    private function __construct() {}
}

<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Console;

use DateTimeImmutable;
use Illuminate\Console\Command;
use Padosoft\LaravelFlow\Exceptions\PersistenceUnavailableException;
use Padosoft\LaravelFlowConnect\Contracts\HolidayProvider;
use Padosoft\LaravelFlowConnect\DispatchReport;
use Padosoft\LaravelFlowConnect\Schedule\ScheduledTriggerRunner;
use Padosoft\LaravelFlowConnect\Support\EmbeddedScheduleGuard;
use Padosoft\LaravelFlowConnect\Triggers\TriggerTypes;

/**
 * Optional: `flow-connect:run-schedules --window=15` runs the
 * {@see ScheduledTriggerRunner}. Schedule it every minute in the host. A
 * {@see HolidayProvider} bound in the container is used for `last_business_day`.
 *
 * @api
 */
final class RunSchedulesCommand extends Command
{
    protected $signature = 'flow-connect:run-schedules {--window=15 : Minutes to look back} {--type='.TriggerTypes::SCHEDULE.' : Trigger type of the schedule bindings}';

    protected $description = 'Start the calendar-scheduled flow bindings that are due.';

    public function handle(ScheduledTriggerRunner $runner): int
    {
        $window = is_numeric($this->option('window')) ? (int) $this->option('window') : 15;
        $type = is_string($this->option('type')) && $this->option('type') !== '' ? $this->option('type') : TriggerTypes::SCHEDULE;
        $holidays = $this->laravel->bound(HolidayProvider::class) ? $this->laravel->make(HolidayProvider::class) : null;

        try {
            EmbeddedScheduleGuard::assertCanListBindings();
        } catch (PersistenceUnavailableException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $report = $runner->run(new DateTimeImmutable('now'), max($window, 1), $type, $holidays instanceof HolidayProvider ? $holidays : null);

        $this->info(sprintf(
            'dispatched=%d duplicate=%d skipped=%d deferred=%d failed=%d',
            $report->count(DispatchReport::DISPATCHED),
            $report->count(DispatchReport::DUPLICATE),
            $report->count(DispatchReport::SKIPPED),
            $report->count(DispatchReport::DEFERRED),
            $report->count(DispatchReport::FAILED),
        ));

        return self::SUCCESS;
    }
}

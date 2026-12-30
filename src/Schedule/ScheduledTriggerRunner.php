<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Schedule;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Padosoft\LaravelFlowConnect\Contracts\HolidayProvider;
use Padosoft\LaravelFlowConnect\Contracts\SystemTriggerRepository;
use Padosoft\LaravelFlowConnect\Contracts\TriggerRepository;
use Padosoft\LaravelFlowConnect\DispatchReport;
use Padosoft\LaravelFlowConnect\Support\EmbeddedScheduleGuard;
use Padosoft\LaravelFlowConnect\Support\TriggerContext;
use Padosoft\LaravelFlowConnect\TriggerBinding;
use Padosoft\LaravelFlowConnect\TriggerDispatcher;
use Padosoft\LaravelFlowConnect\TriggerEvent;
use Padosoft\LaravelFlowConnect\Triggers\TriggerTypes;
use Throwable;

/**
 * Fires the schedule bindings that are due. The host calls {@see self::run()}
 * from its own scheduled command (e.g. every minute): every binding of the
 * trigger type whose {@see CalendarRule} has an occurrence in
 * `(now − window − catch_up, now]` is dispatched once per occurrence. The
 * dedup key names the occurrence, so overlapping windows or a repeated run
 * of the command never start the same occurrence twice (`duplicate`).
 *
 * Binding config read here:
 *
 *  - `calendar`: a {@see CalendarRule} array — missing or invalid → the
 *    binding is reported as `skipped` with reason `invalid_calendar`;
 *  - `input`: array merged into the run input, plus `scheduled_for` (local
 *    ISO 8601) and `scheduled_for_utc` (UTC ISO 8601) of the occurrence;
 *  - `scope`: array carried on the event (gate / tenant);
 *  - `catch_up_minutes`: extra look-back to recover occurrences missed while
 *    the command was not running (0..1440, default 0).
 *
 * @api
 */
final class ScheduledTriggerRunner
{
    public const REASON_INVALID_CALENDAR = 'invalid_calendar';

    public const REASON_MISSING_CONTEXT = 'missing_context';

    public const MAX_CATCH_UP_MINUTES = 1440;

    public function __construct(
        private readonly TriggerRepository $repository,
        private readonly TriggerDispatcher $dispatcher,
        private readonly ?Container $container = null,
    ) {}

    public function run(
        DateTimeImmutable $now,
        int $windowMinutes = 15,
        string $triggerType = TriggerTypes::SCHEDULE,
        ?HolidayProvider $holidays = null,
    ): DispatchReport {
        if ($windowMinutes < 1) {
            throw new InvalidArgumentException(sprintf('windowMinutes must be at least 1, got %d.', $windowMinutes));
        }

        EmbeddedScheduleGuard::assertCanListBindings();

        $entries = [];
        $embedded = EmbeddedScheduleGuard::isEmbedded();

        foreach ($this->bindings($triggerType) as $binding) {
            if ($embedded) {
                $contextProblem = $this->tenantContextProblem($binding);

                if ($contextProblem !== null) {
                    $entries[] = ['bindingId' => $binding->id, 'outcome' => DispatchReport::FAILED, 'reason' => $contextProblem];

                    continue;
                }
            }

            $rule = $this->ruleOf($binding);

            if ($rule === null) {
                $entries[] = ['bindingId' => $binding->id, 'outcome' => DispatchReport::SKIPPED, 'reason' => self::REASON_INVALID_CALENDAR];

                continue;
            }

            $from = $now->modify(sprintf('-%d minutes', $windowMinutes + $this->catchUp($binding)));

            foreach ($rule->occurrencesBetween($from, $now, $holidays) as $occurrence) {
                $report = $this->dispatcher->dispatchBinding($binding, $this->eventFor($binding, $rule, $occurrence, $triggerType));

                array_push($entries, ...$report->entries);
            }
        }

        return new DispatchReport($entries);
    }

    /**
     * @return iterable<TriggerBinding>
     */
    private function bindings(string $triggerType): iterable
    {
        $container = $this->container();
        $system = $container->make(ConfigRepository::class)->get('laravel-flow.embedded.system_connection');

        if (EmbeddedScheduleGuard::isEmbedded() && is_string($system) && $system !== '') {
            return $container->make(SystemTriggerRepository::class)->bindingsForSystem($triggerType);
        }

        if (EmbeddedScheduleGuard::isEmbedded() && $container->bound(SystemTriggerRepository::class)) {
            return $container->make(SystemTriggerRepository::class)->bindingsForSystem($triggerType);
        }

        return $this->repository->bindingsFor($triggerType);
    }

    private function container(): Container
    {
        return $this->container ?? app(Container::class);
    }

    private function tenantContextProblem(TriggerBinding $binding): ?string
    {
        $context = TriggerContext::fromConfig($binding->config['context'] ?? null);

        if ($context === null || $context === []) {
            return self::REASON_MISSING_CONTEXT;
        }

        if ($context === false) {
            return 'invalid_context';
        }

        try {
            $this->container()->make(TriggerContext::class)->requireTenant($context);

            return null;
        } catch (InvalidArgumentException) {
            return 'invalid_context';
        }
    }

    private function ruleOf(TriggerBinding $binding): ?CalendarRule
    {
        $calendar = $binding->config['calendar'] ?? null;

        if (! is_array($calendar)) {
            return null;
        }

        try {
            return CalendarRule::fromArray($calendar);
        } catch (Throwable) {
            return null;
        }
    }

    private function catchUp(TriggerBinding $binding): int
    {
        $minutes = $binding->config['catch_up_minutes'] ?? 0;

        return is_numeric($minutes) ? min(max((int) $minutes, 0), self::MAX_CATCH_UP_MINUTES) : 0;
    }

    private function eventFor(TriggerBinding $binding, CalendarRule $rule, DateTimeImmutable $occurrence, string $triggerType): TriggerEvent
    {
        $input = $binding->config['input'] ?? [];
        $scope = $binding->config['scope'] ?? [];
        $utc = $occurrence->setTimezone(new DateTimeZone('UTC'));

        return new TriggerEvent(
            type: $triggerType,
            payload: (is_array($input) ? $input : []) + [
                'scheduled_for' => $occurrence->setTimezone(new DateTimeZone($rule->timezone))->format('c'),
                'scheduled_for_utc' => $utc->format('c'),
            ],
            dedupKey: sprintf('%s:%s:%s', $triggerType, $binding->id, $utc->format('Y-m-d\TH:i')),
            scope: is_array($scope) ? $scope : [],
        );
    }
}

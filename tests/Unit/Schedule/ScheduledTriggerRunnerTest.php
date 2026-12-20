<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowConnect\Tests\Unit\Schedule;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Padosoft\LaravelFlow\Models\FlowRunRecord;
use Padosoft\LaravelFlowConnect\GateDecision;
use Padosoft\LaravelFlowConnect\Schedule\ScheduledTriggerRunner;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\DispatchingTestCase;
use Padosoft\LaravelFlowConnect\Tests\Fixtures\Triggers\FixedHolidays;
use Padosoft\LaravelFlowConnect\Triggers\TriggerTypes;

final class ScheduledTriggerRunnerTest extends DispatchingTestCase
{
    private function utc(string $at): DateTimeImmutable
    {
        return new DateTimeImmutable($at, new DateTimeZone('UTC'));
    }

    private function runner(): ScheduledTriggerRunner
    {
        return $this->app->make(ScheduledTriggerRunner::class);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function daily(string $time = '08:30', string $tz = 'UTC', array $extra = []): array
    {
        return ['calendar' => ['frequency' => 'daily', 'time' => $time, 'timezone' => $tz]] + $extra;
    }

    public function test_dispatches_an_occurrence_inside_the_window(): void
    {
        $this->bind(TriggerTypes::SCHEDULE, 'orario-1', 'automazione-1', $this->daily('08:30', 'Europe/Rome', ['input' => ['mese' => 'corrente'], 'scope' => ['azienda_id' => 3], 'queue' => 'orari']));

        $report = $this->runner()->run($this->utc('2026-01-14 07:35'), 10);

        $this->assertSame(1, $report->count('dispatched'));
        $run = FlowRunRecord::query()->findOrFail($report->runIds()[0]);
        $this->assertSame(['mese' => 'corrente', 'scheduled_for' => '2026-01-14T08:30:00+01:00', 'scheduled_for_utc' => '2026-01-14T07:30:00+00:00'], $run->input);
        $this->assertSame('orario:orario-1:2026-01-14T07:30', $run->metadata['dedup_key'] ?? null);
        $this->assertSame(hash('sha256', 'orario-1|orario:orario-1:2026-01-14T07:30'), $run->idempotency_key);
        $this->assertSame('orari', $run->queue);
    }

    public function test_nothing_due_outside_the_window(): void
    {
        $this->bind(TriggerTypes::SCHEDULE, 'orario-1', 'automazione-1', $this->daily());

        $this->assertSame([], $this->runner()->run($this->utc('2026-01-14 08:50'), 15)->entries);
        $this->assertSame([], $this->runner()->run($this->utc('2026-01-14 08:29'), 15)->entries);
        $this->assertSame(0, FlowRunRecord::query()->count());
    }

    public function test_the_window_is_closed_at_now_and_open_at_the_start(): void
    {
        $this->bind(TriggerTypes::SCHEDULE, 'orario-1', 'automazione-1', $this->daily());

        $this->assertSame([], $this->runner()->run($this->utc('2026-01-14 08:45'), 15)->entries);
        $this->assertSame(1, $this->runner()->run($this->utc('2026-01-14 08:30'), 15)->count('dispatched'));
    }

    public function test_two_runs_over_the_same_occurrence_start_one_run(): void
    {
        $this->bind(TriggerTypes::SCHEDULE, 'orario-1', 'automazione-1', $this->daily());

        $first = $this->runner()->run($this->utc('2026-01-14 08:31'));
        $second = $this->runner()->run($this->utc('2026-01-14 08:40'));

        $this->assertSame(1, $first->count('dispatched'));
        $this->assertSame(1, $second->count('duplicate'));
        $this->assertSame(0, $second->count('dispatched'));
        $this->assertSame(1, FlowRunRecord::query()->count());
    }

    public function test_duplicate_is_detected_even_when_the_dedup_claim_is_gone(): void
    {
        $this->bind(TriggerTypes::SCHEDULE, 'orario-1', 'automazione-1', $this->daily());
        $first = $this->runner()->run($this->utc('2026-01-14 08:31'));
        $this->dedup->claims = [];

        $second = $this->runner()->run($this->utc('2026-01-14 08:32'));

        $this->assertSame('duplicate', $second->entries[0]['outcome']);
        $this->assertSame($first->runIds()[0], $second->entries[0]['runId'] ?? null);
    }

    public function test_catch_up_recovers_missed_occurrences_each_once(): void
    {
        $this->bind(TriggerTypes::SCHEDULE, 'orario-1', 'automazione-1', $this->daily('08:30', 'UTC', ['catch_up_minutes' => 120]));
        $this->bind(TriggerTypes::SCHEDULE, 'orario-2', 'automazione-2', $this->daily('08:30'));

        $report = $this->runner()->run($this->utc('2026-01-14 10:00'), 15);

        $this->assertSame(1, $report->count('dispatched'));
        $this->assertSame('orario-1', $report->entries[0]['bindingId']);
        $this->assertSame(1, $this->runner()->run($this->utc('2026-01-14 10:05'), 15)->count('duplicate'));
    }

    public function test_catch_up_is_capped_at_one_day(): void
    {
        $this->bind(TriggerTypes::SCHEDULE, 'orario-1', 'automazione-1', $this->daily('08:30', 'UTC', ['catch_up_minutes' => 99999]));

        // two days later: yesterday's 08:30 is within 1440 minutes, the day before is not
        $report = $this->runner()->run($this->utc('2026-01-16 08:00'), 15);

        $this->assertSame(1, $report->count('dispatched'));
        $this->assertSame('2026-01-15T08:30:00+00:00', FlowRunRecord::query()->findOrFail($report->runIds()[0])->input['scheduled_for_utc'] ?? null);
    }

    public function test_several_occurrences_in_the_window_give_one_run_each(): void
    {
        $this->bind(TriggerTypes::SCHEDULE, 'orario-1', 'automazione-1', $this->daily('08:30', 'UTC', ['catch_up_minutes' => 1440]));

        $report = $this->runner()->run($this->utc('2026-01-14 08:40'), 15);

        $this->assertSame(2, $report->count('dispatched'));
    }

    public function test_invalid_or_missing_calendar_is_skipped_without_exception(): void
    {
        $this->bind(TriggerTypes::SCHEDULE, 'orario-1', 'automazione-1', ['calendar' => ['frequency' => 'hourly', 'time' => '08:30']]);
        $this->bind(TriggerTypes::SCHEDULE, 'orario-2', 'automazione-2', []);
        $this->bind(TriggerTypes::SCHEDULE, 'orario-3', 'automazione-2', ['calendar' => 'ogni giorno']);
        $this->bind(TriggerTypes::SCHEDULE, 'orario-4', 'automazione-2', $this->daily());

        $report = $this->runner()->run($this->utc('2026-01-14 08:31'));

        foreach (['orario-1', 'orario-2', 'orario-3'] as $id) {
            $this->assertSame(['bindingId' => $id, 'outcome' => 'skipped', 'reason' => 'invalid_calendar'], $report->for($id));
        }
        $this->assertSame('dispatched', $report->for('orario-4')['outcome'] ?? null);
        $this->assertSame(1, FlowRunRecord::query()->count());
    }

    public function test_only_the_requested_trigger_type_is_read(): void
    {
        $this->bind('orario-custom', 'orario-1', 'automazione-1', $this->daily());
        $this->bind(TriggerTypes::SCHEDULE, 'orario-2', 'automazione-2', $this->daily());

        $report = $this->runner()->run($this->utc('2026-01-14 08:31'), 15, 'orario-custom');

        $this->assertSame(['orario-1'], array_column($report->entries, 'bindingId'));
        $this->assertSame('orario-custom:orario-1:2026-01-14T08:30', FlowRunRecord::query()->firstOrFail()->metadata['dedup_key'] ?? null);
    }

    public function test_last_business_day_uses_the_holiday_provider(): void
    {
        $this->bind(TriggerTypes::SCHEDULE, 'orario-1', 'automazione-1', ['calendar' => ['frequency' => 'last_business_day', 'time' => '17:00']]);
        $holidays = new FixedHolidays(['2026-03-31']);

        $this->assertSame(0, $this->runner()->run($this->utc('2026-03-31 17:05'), 15, TriggerTypes::SCHEDULE, $holidays)->count('dispatched'));
        $this->assertSame(1, $this->runner()->run($this->utc('2026-03-30 17:05'), 15, TriggerTypes::SCHEDULE, $holidays)->count('dispatched'));
    }

    public function test_gate_applies_to_scheduled_bindings(): void
    {
        $this->bind(TriggerTypes::SCHEDULE, 'orario-1', 'automazione-1', $this->daily());
        $this->gate->script('orario-1', GateDecision::skip('chiuso'));

        $report = $this->runner()->run($this->utc('2026-01-14 08:31'));

        $this->assertSame('chiuso', $report->entries[0]['reason'] ?? null);
    }

    public function test_window_must_be_positive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->runner()->run($this->utc('2026-01-14 08:31'), 0);
    }

    public function test_artisan_command_runs_the_runner(): void
    {
        $this->bind(TriggerTypes::SCHEDULE, 'orario-1', 'automazione-1', $this->daily((new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-1 minute')->format('H:i')));

        $this->artisan('flow-connect:run-schedules', ['--window' => 5])
            ->expectsOutputToContain('dispatched=1')
            ->assertSuccessful();
    }
}

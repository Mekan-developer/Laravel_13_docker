<?php

declare(strict_types=1);

namespace App\Monitoring\Console;

use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\Condition;
use App\Monitoring\Domain\ConditionOutcome;
use App\Monitoring\Domain\ErrorOrigin;
use App\Monitoring\Domain\HeartbeatStore;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\StatusReason;
use App\Monitoring\Domain\StatusResolver;
use App\Monitoring\Domain\TargetHealth;
use App\Monitoring\Domain\TargetStateStore;
use App\Monitoring\Services\HealthReport;
use App\Monitoring\Services\TargetRegistry;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Date;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Only reads what the collector stored and checks nothing itself. The exit code
 * says whether the status could be read, not whether everything is healthy.
 */
final class StatusCommand extends Command
{
    protected $signature = 'monitoring:status';

    protected $description = 'Show the last known state of the monitored targets';

    public function handle(Container $container, LoggerInterface $logger): int
    {
        $now = Date::now()->toDateTimeImmutable();

        try {
            $registry = $container->make(TargetRegistry::class);
            $report = HealthReport::read(
                $registry,
                $container->make(TargetStateStore::class),
                $container->make(HeartbeatStore::class),
                $container->make(StatusResolver::class),
                $now,
            );
        } catch (Throwable $e) {
            // The message of a database error names the server, the database and the query.
            $logger->error('The monitoring status could not be read.', get_object_vars(ErrorOrigin::of($e)));
            $this->components->error('The status could not be read. The log says where the error occurred.');

            return self::FAILURE;
        }

        $counts = array_filter($report->overall->counts);

        $this->newLine();
        $this->row('Overall', $report->overall->status, implode(', ', [
            ...array_map(fn (int $count, string $status) => "{$count} {$status}", $counts, array_keys($counts)),
            ...($report->overall->notConfigured > 0 ? ["{$report->overall->notConfigured} not configured"] : []),
        ]));
        $this->components->twoColumnDetail('Collector', $this->details(
            $report->collector->state->value,
            $report->collector->cause === null ? null : $this->words($report->collector->cause->value),
            $this->age($report->collector->lastCompletedAt, $now),
        ));
        $this->newLine();

        foreach ($report->targets as $id => $health) {
            $execution = $report->states[$id]->execution ?? CheckExecution::pending();

            $this->row((string) __($registry->targets[$id]->name), $health->status, $this->details(
                $this->reason($health, $execution),
                $health->status === MonitoringStatus::Unknown && $health->lastKnownStatus !== null
                    ? "last known: {$health->lastKnownStatus->value}"
                    : null,
                $this->age($execution->attemptedAt, $now),
            ));
        }

        $this->newLine();

        return self::SUCCESS;
    }

    private function row(string $name, MonitoringStatus $status, string $details): void
    {
        $color = match ($status) {
            MonitoringStatus::Healthy => 'green',
            MonitoringStatus::Warning => 'yellow',
            MonitoringStatus::Critical => 'red',
            MonitoringStatus::Unknown => 'gray',
        };

        $this->components->twoColumnDetail($name, $this->details($details, "<fg={$color}>{$status->value}</>"));
    }

    private function reason(TargetHealth $health, CheckExecution $execution): ?string
    {
        return match ($health->reason) {
            StatusReason::ConditionsMet => null,
            StatusReason::ConditionViolated => implode(', ', array_map(
                fn (Condition $condition) => $this->words($condition->key),
                array_filter(
                    $execution->result->conditions ?? [],
                    fn (Condition $condition) => in_array($condition->outcome, [ConditionOutcome::Warning, ConditionOutcome::Critical], true),
                ),
            )),
            StatusReason::CheckFailed => $this->details(
                $this->words($health->reason->value),
                $execution->failureReason === null ? null : $this->words($execution->failureReason->value),
            ),
            default => $this->words($health->reason->value),
        };
    }

    private function details(?string ...$details): string
    {
        return implode(' · ', array_filter($details, fn (?string $detail) => $detail !== null && $detail !== ''));
    }

    private function words(string $code): string
    {
        return str_replace('_', ' ', $code);
    }

    private function age(?DateTimeImmutable $at, DateTimeImmutable $now): ?string
    {
        return $at === null ? null : Date::instance($at)->diffForHumans($now, short: true);
    }
}

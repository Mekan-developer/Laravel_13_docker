<?php

declare(strict_types=1);

namespace App\Monitoring\Storage;

use App\Monitoring\Domain\CheckExecution;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\ExecutionState;
use App\Monitoring\Domain\HeartbeatComponent;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\TargetObservation;
use App\Monitoring\Domain\TargetState;
use App\Monitoring\Domain\TargetStateStore;
use App\Monitoring\Services\ResultSerializer;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use stdClass;

final readonly class DatabaseTargetStateStore implements TargetStateStore
{
    private const TABLE = 'monitoring_target_states';

    /**
     * @param  DatabaseHeartbeatStore  $heartbeats  Has to use the same connection, because both share a transaction.
     */
    public function __construct(
        private DatabaseManager $database,
        private string $connection,
        private DatabaseHeartbeatStore $heartbeats,
        private ResultSerializer $serializer,
    ) {}

    public function saveRun(string $runId, array $observations, DateTimeImmutable $completedAt): void
    {
        $rows = [];

        // Everything that can fail without the database fails before the transaction starts.
        foreach ($observations as $observation) {
            if (isset($rows[$observation->targetId])) {
                throw new InvalidArgumentException("The target [{$observation->targetId}] was observed more than once.");
            }

            $rows[$observation->targetId] = $this->row($runId, $observation);
        }

        // Two runs that lock the rows in the same order cannot block each other.
        ksort($rows, SORT_STRING);

        $connection = $this->database->connection($this->connection);
        $table = $connection->getQueryGrammar()->wrapTable(self::TABLE);
        $latestPlausible = StoredTime::latestPlausible(Date::now()->toDateTimeImmutable());

        $connection->transaction(function () use ($connection, $table, $rows, $latestPlausible, $completedAt): void {
            foreach ($rows as $row) {
                $connection->affectingStatement(<<<SQL
                    insert into {$table} as stored (
                        target_id, run_id, state, attempted_at, failure_reason, result, last_known_status, last_healthy_at
                    )
                    values (?, ?, ?, ?, ?, ?, ?, ?)
                    on conflict (target_id) do update set
                        run_id = excluded.run_id,
                        state = excluded.state,
                        attempted_at = excluded.attempted_at,
                        failure_reason = excluded.failure_reason,
                        result = excluded.result,
                        last_known_status = coalesce(excluded.last_known_status, stored.last_known_status),
                        last_healthy_at = coalesce(excluded.last_healthy_at, stored.last_healthy_at)
                    where stored.attempted_at <= excluded.attempted_at or stored.attempted_at > ?
                    SQL, [...$row, $latestPlausible]);
            }

            $this->heartbeats->record(HeartbeatComponent::Collector, $completedAt);
        });
    }

    public function all(): array
    {
        $states = [];

        foreach ($this->database->connection($this->connection)->table(self::TABLE)->orderBy('target_id')->get() as $row) {
            $states[$row->target_id] = new TargetState(
                $row->target_id,
                $row->run_id,
                $this->execution($row),
                MonitoringStatus::tryFrom((string) $row->last_known_status),
                $row->last_healthy_at === null ? null : StoredTime::read($row->last_healthy_at),
            );
        }

        return $states;
    }

    /**
     * @return list<string|null> In the order of the insert statement.
     */
    private function row(string $runId, TargetObservation $observation): array
    {
        $execution = $observation->execution;
        $attemptedAt = $execution->attemptedAt === null ? null : StoredTime::write($execution->attemptedAt);

        return [
            $observation->targetId,
            $runId,
            $execution->state->value,
            $attemptedAt,
            $execution->failureReason?->value,
            $execution->result === null ? null : $this->serializer->encode($execution->result),
            $observation->status === MonitoringStatus::Unknown ? null : $observation->status->value,
            $observation->status === MonitoringStatus::Healthy ? $attemptedAt : null,
        ];
    }

    /**
     * A row that cannot be understood, for example one that a newer version of
     * the application wrote, makes its target unknown instead of hiding all
     * the others behind an error.
     */
    private function execution(stdClass $row): CheckExecution
    {
        $attemptedAt = StoredTime::read($row->attempted_at);

        if ($row->state === ExecutionState::Completed->value) {
            try {
                return CheckExecution::completed($attemptedAt, $this->serializer->decode((string) $row->result));
            } catch (InvalidArgumentException) {
                return CheckExecution::failed($attemptedAt, CheckFailureReason::InternalError);
            }
        }

        return CheckExecution::failed(
            $attemptedAt,
            CheckFailureReason::tryFrom((string) $row->failure_reason) ?? CheckFailureReason::InternalError,
        );
    }
}

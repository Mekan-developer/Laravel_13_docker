<?php

declare(strict_types=1);

namespace App\Monitoring\Storage;

use App\Monitoring\Domain\Heartbeat;
use App\Monitoring\Domain\HeartbeatComponent;
use App\Monitoring\Domain\HeartbeatStore;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;

final readonly class DatabaseHeartbeatStore implements HeartbeatStore
{
    private const TABLE = 'monitoring_heartbeats';

    public function __construct(
        private DatabaseManager $database,
        private string $connection,
    ) {}

    public function record(HeartbeatComponent $component, DateTimeImmutable $at): void
    {
        $connection = $this->database->connection($this->connection);
        $table = $connection->getQueryGrammar()->wrapTable(self::TABLE);
        $time = StoredTime::write($at);

        // A single statement, so that concurrent writers cannot interfere.
        $connection->affectingStatement(<<<SQL
            insert into {$table} as stored (component, first_beat_at, last_beat_at)
            values (?, ?, ?)
            on conflict (component) do update set last_beat_at = excluded.last_beat_at
            where stored.last_beat_at <= excluded.last_beat_at or stored.last_beat_at > ?
            SQL, [$component->value, $time, $time, StoredTime::latestPlausible(Date::now()->toDateTimeImmutable())]);
    }

    public function find(HeartbeatComponent $component): ?Heartbeat
    {
        $row = $this->database->connection($this->connection)
            ->table(self::TABLE)
            ->where('component', $component->value)
            ->first();

        return $row === null
            ? null
            : new Heartbeat(StoredTime::read($row->first_beat_at), StoredTime::read($row->last_beat_at));
    }
}

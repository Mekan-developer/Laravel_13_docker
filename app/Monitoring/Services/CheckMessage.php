<?php

declare(strict_types=1);

namespace App\Monitoring\Services;

use App\Monitoring\Domain\CheckFailed;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\ErrorOrigin;
use InvalidArgumentException;
use JsonException;

/**
 * What the process of a check tells CheckRunner: first that it is ready, then
 * the outcome. Every message is one line that starts with the id of the run, so
 * that it cannot be confused with other output of the process. The errors never
 * quote the data.
 */
final readonly class CheckMessage
{
    /** Bytes, without the end of the line. */
    public const MAX_LENGTH = 65536;

    private const VERSION = 1;

    /**
     * @param  CheckResult|CheckFailed|null  $outcome  Null when the process is ready to start the check.
     */
    private function __construct(public CheckResult|CheckFailed|null $outcome) {}

    public static function ready(): self
    {
        return new self(null);
    }

    public static function outcome(CheckResult|CheckFailed $outcome): self
    {
        return new self($outcome);
    }

    /**
     * How the lines of a run start.
     */
    public static function prefix(string $runId): string
    {
        return "monitoring-check {$runId} ";
    }

    /**
     * @throws InvalidArgumentException
     */
    public function encode(string $runId, string $targetId, ResultSerializer $serializer): string
    {
        $outcome = $this->outcome;

        $data = ['version' => self::VERSION, 'target' => $targetId, ...match (true) {
            $outcome === null => ['event' => 'ready'],
            $outcome instanceof CheckResult => ['event' => 'completed', 'result' => $serializer->encode($outcome)],
            default => [
                'event' => 'failed',
                'reason' => $outcome->reason->value,
                'origin' => $outcome->origin === null ? null : get_object_vars($outcome->origin),
            ],
        }];

        try {
            $line = self::prefix($runId).json_encode($data, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::invalid('cannot be written as JSON');
        }

        return strlen($line) <= self::MAX_LENGTH ? $line : throw self::invalid('is too long');
    }

    /**
     * @return self|null Null when the line is not a message of this run.
     *
     * @throws InvalidArgumentException
     */
    public static function decode(string $line, string $runId, string $targetId, ResultSerializer $serializer): ?self
    {
        $prefix = self::prefix($runId);

        if (! str_starts_with($line, $prefix)) {
            return null;
        }

        if (strlen($line) > self::MAX_LENGTH) {
            throw self::invalid('is too long');
        }

        try {
            $data = json_decode(substr($line, strlen($prefix)), true, 3, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::invalid('is not valid JSON');
        }

        if (! is_array($data) || ($data['version'] ?? null) !== self::VERSION || ($data['target'] ?? null) !== $targetId) {
            throw self::invalid('has another version or target');
        }

        return new self(match ($data['event'] ?? null) {
            'ready' => self::nothing($data),
            'completed' => self::result($data, $serializer),
            'failed' => self::failure($data),
            default => throw self::invalid('has an unknown event'),
        });
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function nothing(array $data): null
    {
        self::assertFields($data, ['version', 'target', 'event']);

        return null;
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function result(array $data, ResultSerializer $serializer): CheckResult
    {
        self::assertFields($data, ['version', 'target', 'event', 'result']);

        return is_string($data['result'])
            ? $serializer->decode($data['result'])
            : throw self::invalid('has an invalid result');
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function failure(array $data): CheckFailed
    {
        self::assertFields($data, ['version', 'target', 'event', 'reason', 'origin']);

        $reason = is_string($data['reason']) ? CheckFailureReason::tryFrom($data['reason']) : null;

        return new CheckFailed(
            $reason ?? throw self::invalid('has an unknown reason'),
            $data['origin'] === null ? null : self::origin($data['origin']),
        );
    }

    private static function origin(mixed $data): ErrorOrigin
    {
        if (! is_array($data)) {
            throw self::invalid('has an invalid origin');
        }

        self::assertFields($data, ['exception', 'file', 'line']);

        if (! is_string($data['exception']) || ! is_string($data['file']) || ! is_int($data['line'])) {
            throw self::invalid('has an invalid origin');
        }

        return new ErrorOrigin($data['exception'], $data['file'], $data['line']);
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<string>  $names
     */
    private static function assertFields(array $data, array $names): void
    {
        if (array_keys($data) !== $names) {
            throw self::invalid('has missing or unknown fields');
        }
    }

    private static function invalid(string $problem): InvalidArgumentException
    {
        return new InvalidArgumentException("The message of the check {$problem}.");
    }
}

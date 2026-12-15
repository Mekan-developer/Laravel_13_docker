<?php

declare(strict_types=1);

namespace App\Monitoring\Checks;

use App\Monitoring\Domain\CheckFailed;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\Condition;
use App\Monitoring\Domain\ConditionOutcome;
use App\Monitoring\Domain\Metric;
use App\Monitoring\Domain\MetricUnavailableReason;
use App\Monitoring\Domain\Target;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;

/**
 * Options:
 *   url              Absolute http(s) address that answers with status 200.
 *                    It comes from the configuration only, never from a user.
 *   connect_timeout  Seconds.
 *   timeout          Seconds for the whole request, including the connection.
 *
 * Redirects are not followed: the request never leaves the configured address.
 */
final class HttpCheck extends InfrastructureCheck
{
    /** The server speaks something else than HTTP. */
    private const MALFORMED = [CURLE_UNSUPPORTED_PROTOCOL, 8 /* CURLE_WEIRD_SERVER_REPLY */];

    public function __construct(private readonly Factory $http) {}

    protected function observe(Target $target): CheckResult
    {
        $url = $this->url($target);
        $error = null;

        try {
            $response = $this->http
                ->connectTimeout($this->seconds($target, 'connect_timeout'))
                ->timeout($this->seconds($target, 'timeout'))
                ->withoutRedirecting()
                // The exceptions differ between Guzzle versions, curl's error code does not.
                ->withOptions(['on_stats' => function (TransferStats $stats) use (&$error): void {
                    $error = $stats->getHandlerErrorData();
                }])
                ->get($url);
        } catch (HttpClientException) {
            if (in_array($error, self::MALFORMED, true)) {
                throw new CheckFailed(CheckFailureReason::InvalidData);
            }

            return $this->unreachable($target, $error === CURLE_OPERATION_TIMEDOUT
                ? UnreachableReason::Timeout
                : UnreachableReason::ConnectionFailed);
        }

        $status = $response->status();
        $responseTime = $this->responseTime($response->handlerStats()['total_time'] ?? null);

        return new CheckResult([
            $this->reachable(),
            $status === 200
                ? new Condition('unexpected_status', ConditionOutcome::Ok)
                : new Condition('unexpected_status', ConditionOutcome::Critical, ['status' => $status]),
        ], [
            $responseTime === null
                ? Metric::unavailable('response_time', MetricUnavailableReason::Failed)
                : Metric::duration('response_time', $responseTime),
            Metric::text('http_status', (string) $status),
        ], $responseTime);
    }

    private function url(Target $target): string
    {
        $url = $target->options['url'] ?? null;
        $parts = is_string($url) ? parse_url($url) : false;

        if (
            ! is_string($url)
            || ! is_array($parts)
            || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            throw new CheckFailed(CheckFailureReason::InternalError);
        }

        return $url;
    }

    private function responseTime(mixed $seconds): ?float
    {
        return is_numeric($seconds) && $seconds >= 0 ? round((float) $seconds * 1000, 2) : null;
    }
}

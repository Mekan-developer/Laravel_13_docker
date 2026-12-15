<?php

namespace Tests\Unit\Monitoring;

use App\Monitoring\Checks\HttpCheck;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\ConditionOutcome;
use App\Monitoring\Domain\MetricUnavailableReason;
use App\Monitoring\Domain\MonitoringStatus;
use App\Monitoring\Domain\Target;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * The real client talks to a scripted local server, never to another host.
 */
#[RequiresPhpExtension('curl')]
class HttpCheckTest extends CheckTestCase
{
    #[DataProvider('targets')]
    public function test_status_200_is_healthy(string $id)
    {
        $server = new ScriptedServer(self::response('200 OK'));
        $target = $this->http($server->port, id: $id);

        $result = $this->check()->run($target);
        [$responseTime, $status] = $target->metricsFrom($result);

        $this->assertSame(['ms' => $result->responseTimeMs], $responseTime->data);
        $this->assertGreaterThan(0, $result->responseTimeMs);
        $this->assertSame(['value' => '200'], $status->data);
        $this->assertStatus(MonitoringStatus::Healthy, $target, $result);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function targets(): array
    {
        return ['app' => ['app'], 'nginx' => ['nginx']];
    }

    #[DataProvider('unexpectedStatuses')]
    public function test_any_other_status_is_critical(string $line, int $status)
    {
        $server = new ScriptedServer(self::response($line));
        $target = $this->http($server->port);

        $result = $this->check()->run($target);

        $this->assertSame(ConditionOutcome::Ok, $result->conditions['unreachable']->outcome);
        $this->assertSame(ConditionOutcome::Critical, $result->conditions['unexpected_status']->outcome);
        $this->assertSame(['status' => $status], $result->conditions['unexpected_status']->params);
        $this->assertSame(['value' => (string) $status], $target->metricsFrom($result)[1]->data);
        $this->assertStatus(MonitoringStatus::Critical, $target, $result);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function unexpectedStatuses(): array
    {
        return [
            'another success' => ['204 No Content', 204],
            'not found' => ['404 Not Found', 404],
            'server error' => ['500 Internal Server Error', 500],
            'bad gateway' => ['502 Bad Gateway', 502],
            'maintenance' => ['503 Service Unavailable', 503],
        ];
    }

    public function test_redirects_are_not_followed()
    {
        $elsewhere = new ScriptedServer(self::response('200 OK'));
        $server = new ScriptedServer(
            self::response('302 Found', "Location: http://127.0.0.1:{$elsewhere->port}/\r\n"),
        );
        $target = $this->http($server->port);

        $result = $this->check()->run($target);

        $this->assertSame(['status' => 302], $result->conditions['unexpected_status']->params);
        $this->assertStatus(MonitoringStatus::Critical, $target, $result);
    }

    /**
     * Windows retries for two seconds before it reports a refused connection,
     * so the limits have to be longer than that.
     */
    public function test_a_refused_connection_is_critical()
    {
        $target = $this->http(ScriptedServer::closedPort(), timeout: 10, connectTimeout: 10);

        $this->assertUnreachable('connection_failed', $target, $this->check()->run($target));
    }

    public function test_a_connection_closed_without_an_answer_is_critical()
    {
        $server = new ScriptedServer(ScriptedServer::CLOSE);
        $target = $this->http($server->port);

        $this->assertUnreachable('connection_failed', $target, $this->check()->run($target));
    }

    public function test_a_host_name_that_cannot_be_resolved_is_critical_and_not_reported()
    {
        $http = new Factory;
        $http->fake(['*' => Factory::failedConnection()]);
        $target = $this->target('app', [
            'url' => 'http://db.internal.example/up',
            'connect_timeout' => 1,
            'timeout' => 1,
        ]);

        $this->assertUnreachable('connection_failed', $target, (new HttpCheck($http))->run($target));
    }

    /**
     * @param  list<string>  $answers
     */
    #[DataProvider('silentServers')]
    public function test_a_server_that_stops_answering_is_critical_after_the_time_limit(array $answers)
    {
        $server = new ScriptedServer(...$answers);
        $target = $this->http($server->port, timeout: 0.5);

        // The first request also loads the client's classes.
        $result = $this->assertTakes(0.45, 2, fn () => $this->check()->run($target));

        $this->assertUnreachable('timeout', $target, $result);
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function silentServers(): array
    {
        return [
            'no answer' => [[]],
            'status 200, but the content never ends' => [["HTTP/1.1 200 OK\r\nContent-Length: 99\r\n\r\nok"]],
        ];
    }

    #[DataProvider('invalidAnswers')]
    public function test_an_invalid_answer_fails_the_check(string $answer)
    {
        $server = new ScriptedServer($answer);

        $this->assertFails(CheckFailureReason::InvalidData, $this->check(), $this->http($server->port));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidAnswers(): array
    {
        return [
            'another protocol' => ["-ERR unknown command\r\n"],
            'unknown version' => ["HTTP/9.9 200 OK\r\n\r\n"],
        ];
    }

    public function test_a_response_time_that_was_not_measured_stays_empty()
    {
        $http = new Factory;
        $http->fake(['*' => Factory::response('ok')]);
        $target = $this->http(80);

        $result = (new HttpCheck($http))->run($target);

        $this->assertNull($result->responseTimeMs);
        $this->assertUnavailable(MetricUnavailableReason::Failed, $target->metricsFrom($result)[0]);
        $this->assertStatus(MonitoringStatus::Healthy, $target, $result);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    #[DataProvider('misconfigurations')]
    public function test_a_misconfigured_check_fails_without_sending_a_request(array $options)
    {
        $http = new Factory;
        $http->fake();

        $this->assertFails(
            CheckFailureReason::InternalError,
            new HttpCheck($http),
            $this->target('app', ['url' => 'http://127.0.0.1/up', 'connect_timeout' => 1, 'timeout' => 1, ...$options]),
        );
        $http->assertNothingSent();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function misconfigurations(): array
    {
        return [
            'no url' => [['url' => null]],
            'empty url' => [['url' => '']],
            'relative url' => [['url' => '/up']],
            'another scheme' => [['url' => 'file:///etc/hostname']],
            'credentials in the url' => [['url' => 'http://secret-user:secret-password@db.internal.example/up']],
            'unlimited connect timeout' => [['connect_timeout' => 0]],
            'no timeout' => [['timeout' => null]],
        ];
    }

    private function check(): HttpCheck
    {
        return new HttpCheck(new Factory);
    }

    private function http(int $port, int|float $timeout = 2, string $id = 'app', int|float $connectTimeout = 1): Target
    {
        return $this->target($id, [
            'url' => "http://127.0.0.1:{$port}/up",
            'connect_timeout' => $connectTimeout,
            'timeout' => $timeout,
        ]);
    }

    private static function response(string $status, string $headers = ''): string
    {
        return "HTTP/1.1 {$status}\r\n{$headers}Content-Length: 0\r\nConnection: close\r\n\r\n";
    }
}

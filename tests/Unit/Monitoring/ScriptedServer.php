<?php

namespace Tests\Unit\Monitoring;

use RuntimeException;

/**
 * A local TCP server that answers the first request of a connection with the
 * first answer, the second request with the second one, and then stays silent
 * without closing the connection. It lets the real clients run into a timeout.
 */
final class ScriptedServer
{
    public const CLOSE = 'close the connection';

    private const SCRIPT = <<<'PHP'
        [$close, $answers] = unserialize(base64_decode($argv[1]));
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($server, false), "\n";
        $open = [];

        while ($connection = stream_socket_accept($server, 30)) {
            $open[] = $connection;

            foreach ($answers as $answer) {
                if ((string) fread($connection, 8192) === '') {
                    break;
                }

                if ($answer === $close) {
                    fclose($connection);
                    break;
                }

                fwrite($connection, $answer);
            }
        }
        PHP;

    public readonly int $port;

    /** @var resource */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    public function __construct(string ...$answers)
    {
        $process = proc_open(
            [PHP_BINARY, '-r', self::SCRIPT, '--', base64_encode(serialize([self::CLOSE, $answers]))],
            [1 => ['pipe', 'w']],
            $this->pipes,
        );

        if ($process === false) {
            throw new RuntimeException('The local server could not be started.');
        }

        $this->process = $process;
        $this->port = (int) substr((string) strrchr(trim((string) fgets($this->pipes[1])), ':'), 1);
    }

    public function __destruct()
    {
        proc_terminate($this->process);
    }

    /**
     * A port nothing listens on.
     */
    public static function closedPort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');

        if ($server === false) {
            throw new RuntimeException('No local port is available.');
        }

        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        fclose($server);

        return $port;
    }
}

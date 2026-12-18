<?php

namespace Tests\Unit\Monitoring;

use App\Monitoring\Domain\CheckFailed;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\Condition;
use App\Monitoring\Domain\ConditionOutcome;
use App\Monitoring\Domain\ErrorOrigin;
use App\Monitoring\Domain\Metric;
use App\Monitoring\Services\CheckMessage;
use App\Monitoring\Services\ResultSerializer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CheckMessageTest extends TestCase
{
    private const RUN = '0199aaaa-bbbb-7ccc-8ddd-eeeeeeeeeeee';

    private const PREFIX = 'monitoring-check '.self::RUN.' ';

    public function test_ready_has_no_outcome()
    {
        $line = $this->encode(CheckMessage::ready());

        $this->assertSame(self::PREFIX.'{"version":1,"target":"database","event":"ready"}', $line);
        $this->assertNull($this->decode($line)?->outcome);
        $this->assertNotNull($this->decode($line));
    }

    public function test_a_result_is_transferred_completely()
    {
        $result = new CheckResult(
            [new Condition('unreachable', ConditionOutcome::Critical, ['reason' => "line\nbreak <error>"])],
            [Metric::duration('response_time', 1.0), Metric::text('version', 'Grüße "17"')],
            1.5,
        );

        $line = $this->encode(CheckMessage::outcome($result));

        $this->assertStringNotContainsString("\n", $line);
        $this->assertEquals($result, $this->decode($line)?->outcome);
    }

    public function test_a_failure_is_transferred_with_and_without_its_origin()
    {
        $origin = new ErrorOrigin('App\Broken', 'app/Broken.php', 12);

        foreach ([$origin, null] as $expected) {
            $failed = $this->decode($this->encode(
                CheckMessage::outcome(new CheckFailed(CheckFailureReason::InvalidData, $expected)),
            ))?->outcome;

            $this->assertInstanceOf(CheckFailed::class, $failed);
            $this->assertSame(CheckFailureReason::InvalidData, $failed->reason);
            $this->assertEquals($expected, $failed->origin);
        }
    }

    public function test_other_output_is_not_a_message()
    {
        $json = '{"version":1,"target":"database","event":"ready"}';

        foreach ([
            '',
            'Deprecated: something in file.php on line 3',
            $json,
            ' '.self::PREFIX.$json,
            'monitoring-check 0199aaaa-bbbb-7ccc-8ddd-ffffffffffff '.$json,
            str_repeat('x', CheckMessage::MAX_LENGTH + 1),
        ] as $line) {
            $this->assertNull($this->decode($line));
        }
    }

    #[DataProvider('invalidMessages')]
    public function test_an_invalid_message_is_rejected_without_quoting_it(string $json)
    {
        try {
            $this->decode(self::PREFIX.$json);
        } catch (InvalidArgumentException $e) {
            $this->assertStringNotContainsString('secret', $e->getMessage());
            $this->assertNull($e->getPrevious());

            return;
        }

        $this->fail('The message was accepted.');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidMessages(): array
    {
        $message = fn (string $rest, string $start = '"version":1,"target":"database"') => ["{{$start},{$rest}}"];
        $result = (string) json_encode('{"response_time_ms":null,"conditions":[],"metrics":[]}');
        $origin = '"exception":"secret","file":"a.php","line":1';

        return [
            'empty' => [''],
            'not JSON' => ['secret'],
            'serialized PHP' => ['O:8:"stdClass":1:{s:6:"secret";i:1;}'],
            'cut off' => ['{"version":1,"target":"database","event":"rea'],
            'something after the message' => ['{"version":1,"target":"database","event":"ready"}secret'],
            'not an object' => ['"secret"'],
            'a list' => ['[1,"database","ready"]'],
            'nested too deep' => $message('"event":"failed","reason":"timeout","origin":{"exception":["secret"]}'),
            'another version' => $message('"event":"ready"', '"version":2,"target":"database"'),
            'the version as text' => $message('"event":"ready"', '"version":"1","target":"database"'),
            'no version' => $message('"event":"ready"', '"target":"database"'),
            'another target' => $message('"event":"ready"', '"version":1,"target":"secret"'),
            'no event' => $message('"result":"secret"'),
            'an unknown event' => $message('"event":"secret"'),
            'an event that is not a text' => $message('"event":true'),
            'ready with more fields' => $message('"event":"ready","note":"secret"'),
            'completed without a result' => $message('"event":"completed"'),
            'completed with more fields' => $message("\"event\":\"completed\",\"result\":{$result},\"note\":\"secret\""),
            'a result that is not a text' => $message('"event":"completed","result":[]'),
            'an invalid result' => $message('"event":"completed","result":"{\"secret\":1}"'),
            'failed without an origin' => $message('"event":"failed","reason":"timeout"'),
            'an unknown reason' => $message('"event":"failed","reason":"secret","origin":null'),
            'a reason that is not a text' => $message('"event":"failed","reason":1,"origin":null'),
            'an origin that is not an object' => $message('"event":"failed","reason":"timeout","origin":"secret"'),
            'an origin with a message' => $message("\"event\":\"failed\",\"reason\":\"timeout\",\"origin\":{{$origin},\"message\":\"secret\"}"),
            'an origin with a wrong type' => $message('"event":"failed","reason":"timeout","origin":{"exception":"secret","file":"a.php","line":"1"}'),
            'an origin with an absolute file' => $message('"event":"failed","reason":"timeout","origin":{"exception":"A","file":"/secret/a.php","line":1}'),
            'an exception that is not a class' => $message('"event":"failed","reason":"timeout","origin":{"exception":"secret text","file":"a.php","line":1}'),
        ];
    }

    public function test_the_length_is_limited_on_both_sides()
    {
        $message = fn (int $length) => CheckMessage::outcome(new CheckResult([], [Metric::text('text', str_repeat('x', $length))]));
        $overhead = strlen($this->encode($message(1))) - 1;

        $longest = $this->encode($message(CheckMessage::MAX_LENGTH - $overhead));
        $this->assertSame(CheckMessage::MAX_LENGTH, strlen($longest));
        $this->assertNotNull($this->decode($longest));

        foreach ([
            fn () => $this->encode($message(CheckMessage::MAX_LENGTH - $overhead + 1)),
            fn () => $this->decode($longest.' '),
        ] as $tooLong) {
            try {
                $tooLong();
            } catch (InvalidArgumentException $e) {
                $this->assertSame('The message of the check is too long.', $e->getMessage());

                continue;
            }

            $this->fail('A message that is too long was accepted.');
        }
    }

    private function encode(CheckMessage $message): string
    {
        return $message->encode(self::RUN, 'database', new ResultSerializer);
    }

    private function decode(string $line): ?CheckMessage
    {
        return CheckMessage::decode($line, self::RUN, 'database', new ResultSerializer);
    }
}

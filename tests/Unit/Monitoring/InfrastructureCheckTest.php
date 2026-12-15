<?php

namespace Tests\Unit\Monitoring;

use App\Monitoring\Checks\InfrastructureCheck;
use App\Monitoring\Domain\CheckFailed;
use App\Monitoring\Domain\CheckFailureReason;
use App\Monitoring\Domain\CheckResult;
use App\Monitoring\Domain\ErrorOrigin;
use App\Monitoring\Domain\Target;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

class InfrastructureCheckTest extends CheckTestCase
{
    /**
     * The collector interrupts a check with the reason "timeout".
     */
    #[DataProvider('reasons')]
    public function test_the_reason_of_a_failed_check_is_kept(CheckFailureReason $reason, string $message)
    {
        $error = new CheckFailed($reason);

        $this->assertSame($message, $error->getMessage());
        $this->assertFails($reason, $this->checkThrowing($error), $this->target('app', []));
    }

    /**
     * @return array<string, array{CheckFailureReason, string}>
     */
    public static function reasons(): array
    {
        return [
            'timeout' => [CheckFailureReason::Timeout, 'The check could not be carried out: timeout.'],
            'invalid data' => [CheckFailureReason::InvalidData, 'The check could not be carried out: invalid_data.'],
            'internal error' => [CheckFailureReason::InternalError, 'The check could not be carried out: internal_error.'],
        ];
    }

    public function test_an_unexpected_error_is_an_internal_error_without_details()
    {
        $error = new RuntimeException('secret-user:secret-password@db.internal.example/secret-database');

        $this->assertFails(
            CheckFailureReason::InternalError,
            $this->checkThrowing($error),
            $this->target('app', []),
        );
    }

    public function test_an_unexpected_error_leaves_its_origin_for_the_log()
    {
        $error = new RuntimeException('secret-user:secret-password@db.internal.example/secret-database');
        $origin = $this->originOf($error);

        $this->assertNotNull($origin);
        $this->assertSame(RuntimeException::class, $origin->exception);
        $this->assertSame('tests/Unit/Monitoring/InfrastructureCheckTest.php', $origin->file);
        $this->assertSame($error->getLine(), $origin->line);
        $this->assertNoSecrets((string) json_encode($origin));
    }

    public function test_a_check_that_fails_on_purpose_has_no_origin()
    {
        $this->assertNull($this->originOf(new CheckFailed(CheckFailureReason::InvalidData)));
    }

    private function originOf(Throwable $error): ?ErrorOrigin
    {
        try {
            $this->checkThrowing($error)->run($this->target('app', []));
        } catch (CheckFailed $e) {
            return $e->origin;
        }

        $this->fail('The check did not fail.');
    }

    private function checkThrowing(Throwable $error): InfrastructureCheck
    {
        return new class($error) extends InfrastructureCheck
        {
            public function __construct(private readonly Throwable $error) {}

            protected function observe(Target $target): CheckResult
            {
                throw $this->error;
            }
        };
    }
}

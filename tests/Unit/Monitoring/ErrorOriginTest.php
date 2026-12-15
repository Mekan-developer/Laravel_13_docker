<?php

namespace Tests\Unit\Monitoring;

use App\Monitoring\Domain\ErrorOrigin;
use ErrorException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ErrorOriginTest extends TestCase
{
    private const SECRET = 'secret-password';

    public function test_it_names_the_class_the_relative_file_and_the_line()
    {
        $error = new RuntimeException(self::SECRET, previous: new RuntimeException(self::SECRET));
        $line = __LINE__ - 1;

        $this->assertSame(
            ['exception' => RuntimeException::class, 'file' => 'tests/Unit/Monitoring/ErrorOriginTest.php', 'line' => $line],
            get_object_vars(ErrorOrigin::of($error)),
        );
    }

    /**
     * PHP appends the full path of the file to the name of an anonymous class.
     */
    public function test_an_anonymous_class_does_not_reveal_its_path()
    {
        $origin = ErrorOrigin::of(new class(self::SECRET) extends RuntimeException {});

        $this->assertSame('RuntimeException@anonymous', $origin->exception);
    }

    public function test_evaluated_code_is_found_by_its_file()
    {
        $error = eval('return new RuntimeException("secret-password");');

        $this->assertSame('tests/Unit/Monitoring/ErrorOriginTest.php', ErrorOrigin::of($error)->file);
    }

    #[DataProvider('filesOutsideTheProject')]
    public function test_a_file_outside_the_project_keeps_only_its_name(string $file, string $expected)
    {
        $this->assertSame($expected, ErrorOrigin::of(new ErrorException('', 0, E_ERROR, $file, 7))->file);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function filesOutsideTheProject(): array
    {
        $project = dirname(__DIR__, 3);

        return [
            'linux' => ['/home/secret-user/Client.php', 'Client.php'],
            'windows' => ['C:\\Users\\secret-user\\Client.php', 'Client.php'],
            'no file' => ['', 'unknown'],
            'characters that are not allowed' => ["/tmp/a\nb.php", 'a_b.php'],
            'a folder whose name starts like the project' => [$project.'-old/Client.php', 'Client.php'],
        ];
    }

    #[DataProvider('invalidOrigins')]
    public function test_invalid_values_are_rejected(string $exception, string $file, int $line)
    {
        $this->expectException(InvalidArgumentException::class);

        new ErrorOrigin($exception, $file, $line);
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function invalidOrigins(): array
    {
        return [
            'no class' => ['', 'app/Check.php', 1],
            'a message instead of a class' => ['Connection to db failed', 'app/Check.php', 1],
            'a line break after the class' => ["RuntimeException\n", 'app/Check.php', 1],
            'no file' => ['RuntimeException', '', 1],
            'an absolute file' => ['RuntimeException', '/var/www/Check.php', 1],
            'an absolute windows file' => ['RuntimeException', 'C:/www/Check.php', 1],
            'an address' => ['RuntimeException', 'pgsql://secret-user@db/Check.php', 1],
            'a file above the project' => ['RuntimeException', 'app/../../Check.php', 1],
            'a line break in the file' => ['RuntimeException', "app/Check.php\nsecret", 1],
            'a negative line' => ['RuntimeException', 'app/Check.php', -1],
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Monitoring\Domain;

use InvalidArgumentException;
use Throwable;

/**
 * Where an unexpected error came from, so that it can be found in the code. It
 * never holds the message, the arguments or the stack trace of the error: those
 * may contain addresses or credentials.
 */
final readonly class ErrorOrigin
{
    /**
     * @param  string  $exception  Class name of the error.
     * @param  string  $file  Relative to the project, with forward slashes.
     */
    public function __construct(
        public string $exception,
        public string $file,
        public int $line,
    ) {
        if (preg_match('/^[A-Za-z_\x80-\xff][\w\\\\\x80-\xff]*(@anonymous)?$/D', $exception) !== 1) {
            throw new InvalidArgumentException('The origin of an error needs a class name.');
        }

        if (preg_match('#^(?!/)(?!.*(^|/)\.\.(/|$))[^\\\\:\x00-\x1f]+$#D', $file) !== 1) {
            throw new InvalidArgumentException('The origin of an error needs a file inside the project.');
        }

        if ($line < 0) {
            throw new InvalidArgumentException('The origin of an error needs a valid line.');
        }
    }

    /**
     * It is called while an error is being handled, so it accepts any error.
     */
    public static function of(Throwable $error): self
    {
        // The name of an anonymous class goes on with a null byte and its full path.
        $exception = explode("\0", $error::class)[0];

        return new self($exception, self::relative($error->getFile()), $error->getLine());
    }

    /**
     * A file outside the project keeps only its name.
     */
    private static function relative(string $file): string
    {
        $file = str_replace('\\', '/', $file);
        $project = str_replace('\\', '/', dirname(__DIR__, 3)).'/';

        $file = str_starts_with($file, $project) ? substr($file, strlen($project)) : basename($file);

        // Evaluated code is reported as "File.php(12) : eval()'d code".
        $file = (string) preg_replace(['/\(\d+\) : .*$/s', '/[:\x00-\x1f]/'], ['', '_'], $file);

        return $file === '' ? 'unknown' : $file;
    }
}

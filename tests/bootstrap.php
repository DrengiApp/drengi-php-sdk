<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

function check(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('Check failed at line ' . debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
    }
}

/**
 * @template E of Throwable
 * @param class-string<E> $class
 * @return E
 */
function fails(string $class, Closure $call): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return $e;
        }
        throw $e;
    }
    throw new RuntimeException("Expected $class.");
}

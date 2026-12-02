<?php
declare(strict_types=1);

// Mini-runner sans dépendance : autoload App\ + assertions minimales.
spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $file = __DIR__ . '/../app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) require $file;
    }
});

final class TestSkipped extends RuntimeException {}

abstract class TestCase
{
    protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new AssertionError(($message !== '' ? "$message : " : '')
                . 'attendu ' . var_export($expected, true) . ', obtenu ' . var_export($actual, true));
        }
    }

    protected function assertTrue(mixed $value, string $message = ''): void
    {
        $this->assertSame(true, $value, $message);
    }

    protected function assertThrows(string $class, callable $fn, ?int $status = null): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            if (!$e instanceof $class) throw new AssertionError("exception attendue $class, obtenue " . $e::class);
            if ($status !== null && ($e->status ?? null) !== $status) {
                throw new AssertionError("statut attendu $status, obtenu " . var_export($e->status ?? null, true));
            }
            return;
        }
        throw new AssertionError("exception attendue $class, aucune levée");
    }
}

<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$files = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__)), '/Test\.php$/');
$passed = $failed = $skipped = 0;
foreach ($files as $file) {
    require_once $file->getPathname();
}
foreach (get_declared_classes() as $class) {
    if (!is_subclass_of($class, TestCase::class) || (new ReflectionClass($class))->isAbstract()) continue;
    foreach (get_class_methods($class) as $method) {
        if (!str_starts_with($method, 'test')) continue;
        try {
            (new $class())->$method();
            $passed++;
            echo "  ok    $class::$method\n";
        } catch (TestSkipped $e) {
            $skipped++;
            echo "  ignoré $class::$method — {$e->getMessage()}\n";
        } catch (Throwable $e) {
            $failed++;
            echo "  ÉCHEC $class::$method — {$e->getMessage()}\n";
        }
    }
}
echo ($failed === 0 ? "\nTous les tests unitaires passent ($passed, $skipped ignoré(s)).\n" : "\n$failed échec(s), $passed réussite(s).\n");
exit($failed === 0 ? 0 : 1);

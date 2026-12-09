<?php
declare(strict_types=1);
// Usage : php bin/sync-hierarchie.php   (variables DB_* et DHIS2_* définies, comme pour l'application)
spl_autoload_register(function (string $class): void {
    $file = __DIR__ . '/../app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (str_starts_with($class, 'App\\') && is_file($file)) require $file;
});
try {
    echo json_encode((new App\Services\HierarchySync())->run(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

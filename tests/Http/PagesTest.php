<?php
declare(strict_types=1);

use App\Http\Kernel;

final class PagesTest extends TestCase
{
    public function testPagesDuParcoursAnalytiqueSontDeclarees(): void
    {
        $constant = (new ReflectionClass(Kernel::class))->getReflectionConstant('PAGES');
        $pages = $constant->getValue();
        foreach (['/analyses', '/previsions', '/imports'] as $path) {
            $this->assertTrue(isset($pages[$path]), "Route de page absente : $path");
        }
    }

    public function testPagesHistoriquesRestentDisponibles(): void
    {
        $pages = (new ReflectionClass(Kernel::class))->getReflectionConstant('PAGES')->getValue();
        foreach (['/', '/carte', '/communes', '/import-climat', '/import-dhis2'] as $path) {
            $this->assertTrue(isset($pages[$path]), "Route historique absente : $path");
        }
    }
}

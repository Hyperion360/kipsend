<?php // tests/Controllers/RouteSurfaceTest.php
namespace App\Tests\Controllers;
use PHPUnit\Framework\TestCase;

/** The router serves every public method of a controller, so a helper there is a web address. */
final class RouteSurfaceTest extends TestCase
{
    public function test_no_controller_has_a_public_static_method(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/app/src/Controllers/*.php') ?: [];
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $class = new \ReflectionClass('App\\Controllers\\' . basename($file, '.php'));
            foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                $this->assertFalse($method->isStatic(), $class->getShortName() . '::' . $method->getName() . '() can be called from the web');
            }
        }
    }
}

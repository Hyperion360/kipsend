<?php // tests/DeployTest.php
namespace App\Tests;
use PHPUnit\Framework\TestCase;

/** Guards the deploy folder against drift from the app's settings and the house style. */
final class DeployTest extends TestCase
{
    private string $root;

    protected function setUp(): void { $this->root = dirname(__DIR__); }

    /** @return list<string> */
    private function files(): array
    {
        $out = [$this->root . '/docs/deploy.md'];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/deploy', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && $f->getFilename() !== 'env') $out[] = $f->getPathname();
        }
        return $out;
    }

    public function testEnvExampleCoversEveryVariableTheConfigReads(): void
    {
        preg_match_all("/getenv\\('([A-Z0-9_]+)'\\)/", (string) file_get_contents($this->root . '/config.php'), $m);
        $example = (string) file_get_contents($this->root . '/deploy/env.example');
        foreach (array_unique($m[1]) as $name) {
            // Present either as a setting or as a commented-out one.
            $this->assertMatchesRegularExpression('/^#?' . $name . '=/m', $example, "$name is missing from deploy/env.example");
        }
    }

    public function testNoEmDashesAndNoHomePaths(): void
    {
        foreach ($this->files() as $f) {
            $text = (string) file_get_contents($f);
            $this->assertStringNotContainsString("\u{2014}", $text, "$f has an em dash");
            $this->assertStringNotContainsString('/Users/', $text, "$f has a home path");
        }
    }

    public function testNoTemplateKeepsAnUnknownPlaceholder(): void
    {
        $known = ['@HELO_NAME@', '@PUBLIC_HOST@', '@BIND_ADDRESS@'];
        foreach ($this->files() as $f) {
            if (str_ends_with($f, '.md') || str_ends_with($f, 'install.sh')) continue;
            preg_match_all('/@[A-Z][A-Z_]+@/', (string) file_get_contents($f), $m);
            foreach ($m[0] as $p) $this->assertContains($p, $known, "$f has placeholder $p");
        }
    }

    public function testSecretsAreNotShippedInTheEnvExample(): void
    {
        $this->assertMatchesRegularExpression('/^KIPSEND_SECRET=CHANGE_ME$/m', (string) file_get_contents($this->root . '/deploy/env.example'));
        $this->assertDoesNotMatchRegularExpression('/^(KIP_TRUSTED_PROXY|KIPSEND_WEBHOOKS_ALLOW_HTTP)=/m', (string) file_get_contents($this->root . '/deploy/env.example'));
    }
}

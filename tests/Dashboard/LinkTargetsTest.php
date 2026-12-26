<?php // tests/Dashboard/LinkTargetsTest.php
namespace App\Tests\Dashboard;
use PHPUnit\Framework\TestCase;

/** A link that stands alone on its line gets a thumb-sized box. Links inside a sentence stay as text. */
final class LinkTargetsTest extends TestCase
{
    public function test_every_link_alone_in_its_paragraph_is_marked_standalone(): void
    {
        $views = dirname(__DIR__, 2) . '/app/views';
        $bare = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($views, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $html = preg_replace('/<\?.*?\?>/s', 'X', file_get_contents($file->getPathname()));
            preg_match_all('~<p(?:\s[^>]*)?>\s*(<a\s[^>]*>)(?:(?!</?a[\s>]).)*</a>\s*</p>~s', $html, $found);
            foreach ($found[1] as $tag) {
                if (!str_contains($tag, 'ks-standalone')) $bare[] = substr($file->getPathname(), strlen($views) + 1) . ': ' . $tag;
            }
        }
        sort($bare);
        $this->assertSame([], $bare);
    }
}

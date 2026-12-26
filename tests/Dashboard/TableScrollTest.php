<?php
namespace App\Tests\Dashboard;

use PHPUnit\Framework\TestCase;

/** A table that scrolls sideways on a narrow screen has to be scrollable from the keyboard too. */
final class TableScrollTest extends TestCase
{
    public function test_every_scrolling_table_takes_focus_and_has_a_name(): void
    {
        $wraps = 0;
        foreach (glob(__DIR__ . '/../../app/views/{,*/}*.php', GLOB_BRACE) as $file) {
            $view = file_get_contents($file);
            preg_match_all('/<div class="ks-tablewrap"[^>]*>/', $view, $found);
            foreach ($found[0] as $tag) {
                $wraps++;
                $this->assertStringContainsString(' tabindex="0" role="region" ', $tag, $file);
                $this->assertMatchesRegularExpression('/ aria-label(ledby)?="[^"]+"/', $tag, $file);
                if (preg_match('/ aria-labelledby="([^"]+)"/', $tag, $id)) {
                    $this->assertStringContainsString('id="' . $id[1] . '"', $view, $file);
                    // Two landmarks with one name can't be told apart, so the section keeps its heading to itself.
                    $this->assertSame(1, substr_count($view, 'aria-labelledby="' . $id[1] . '"'), $file);
                }
            }
        }
        $this->assertGreaterThanOrEqual(10, $wraps);
    }
}

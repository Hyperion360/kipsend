<?php // tests/Content/ScorerFactoryTest.php
namespace App\Tests\Content;
use App\Mail\Content\{NullScorer, PhraseListScorer, ScorerFactory};
use PHPUnit\Framework\TestCase;

final class ScorerFactoryTest extends TestCase
{
    public function test_unset_means_disabled(): void
    {
        $this->assertInstanceOf(NullScorer::class, ScorerFactory::make(null));
        $this->assertInstanceOf(NullScorer::class, ScorerFactory::make('  '));
        $this->assertNull(ScorerFactory::make(null)->score('a', 'b', null));
    }

    public function test_the_bundled_scorer_resolves_with_or_without_a_leading_backslash(): void
    {
        $cfg = ['spam_phrases_file' => '/nonexistent/phrases.json'];
        $log = sys_get_temp_dir() . '/kipsend-factory-' . bin2hex(random_bytes(4)) . '.log';
        $old = ini_set('error_log', $log); // the missing file logs its one warning here, not to the test output
        try {
            $this->assertInstanceOf(PhraseListScorer::class, ScorerFactory::make(PhraseListScorer::class, $cfg));
            $this->assertInstanceOf(PhraseListScorer::class, ScorerFactory::make('\\' . PhraseListScorer::class, $cfg));
        } finally {
            ini_set('error_log', (string) $old);
            @unlink($log);
        }
    }

    public function test_a_missing_class_fails_clearly(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('does not exist');
        ScorerFactory::make('Nope\\Missing');
    }

    public function test_a_class_that_is_not_a_scorer_fails_clearly(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('implementing');
        ScorerFactory::make(\ArrayObject::class);
    }
}

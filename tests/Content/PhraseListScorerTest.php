<?php // tests/Content/PhraseListScorerTest.php
namespace App\Tests\Content;
use App\Mail\Content\{ContentScore, PhraseListScorer};
use PHPUnit\Framework\TestCase;

/** The documented formula, checked against a tiny invented list. */
final class PhraseListScorerTest extends TestCase
{
    private string $file;
    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/kipsend-phrases-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($this->file, json_encode(['categories' => [
            'urgency' => ['pronto pronto'], 'money' => ['gold coins'], 'shady' => ['secret door'],
            'overpromise' => ['totally guaranteed'], 'unnatural' => ['greetings dear'],
        ]]));
    }

    protected function tearDown(): void { if (is_file($this->file)) unlink($this->file); }

    private function scorer(?string $path = null): PhraseListScorer
    {
        return new PhraseListScorer(['spam_phrases_file' => $path ?? $this->file], function (string $m): void { $this->warnings[] = $m; });
    }

    private function score(string $subject, ?string $text, ?string $html = null): ContentScore
    {
        $s = $this->scorer()->score($subject, $text, $html);
        $this->assertNotNull($s);
        return $s;
    }

    public function test_clean_copy_is_a_perfect_great(): void
    {
        $s = $this->score('Your receipt', 'Thanks for your order.');
        $this->assertSame([100, 'Great', []], [$s->score, $s->rating, $s->categories]);
    }

    public function test_each_match_costs_one_point_and_the_subject_counts_double(): void
    {
        $this->assertSame(99, $this->score('Hi', 'greetings dear')->score);
        $this->assertSame(98, $this->score('greetings dear', 'Hello')->score, 'a subject hit is 1 + 1');
        $this->assertSame(97, $this->score('greetings dear', 'greetings dear')->score);
        $this->assertSame(['unnatural' => 2], $this->score('greetings dear', 'greetings dear')->categories, 'counts are per match, not doubled');
    }

    public function test_money_and_shady_add_twenty_urgency_and_overpromise_add_ten_once_each(): void
    {
        $this->assertSame(79, $this->score('Hi', 'gold coins')->score, '1 + 20');
        $this->assertSame(79, $this->score('Hi', 'secret door')->score);
        $this->assertSame(78, $this->score('Hi', 'gold coins secret door')->score, '2 + 20: money and shady share one bonus');
        $this->assertSame(89, $this->score('Hi', 'pronto pronto')->score, '1 + 10');
        $this->assertSame(88, $this->score('Hi', 'pronto pronto totally guaranteed')->score, '2 + 10: urgency and overpromise share one bonus');
        $this->assertSame(68, $this->score('Hi', 'pronto pronto gold coins')->score, '2 + 20 + 10: the two bonuses stack');
    }

    public function test_rating_bands_sit_at_five_and_twenty(): void
    {
        $unnatural = fn (int $n) => $this->score('Hi', implode(' ', array_fill(0, $n, 'greetings dear')));
        $this->assertSame('Great', $unnatural(5)->rating);
        $this->assertSame('Okay', $unnatural(6)->rating);
        $this->assertSame('Okay', $unnatural(20)->rating);
        $this->assertSame('Poor', $unnatural(21)->rating);
        $this->assertSame(95, $unnatural(5)->score);
        $this->assertSame(79, $unnatural(21)->score);
    }

    public function test_the_score_never_goes_below_zero(): void
    {
        $s = $this->score('gold coins', implode(' ', array_fill(0, 150, 'greetings dear')));
        $this->assertSame([0, 'Poor'], [$s->score, $s->rating]);
    }

    public function test_matching_is_case_insensitive_and_respects_word_boundaries(): void
    {
        $this->assertSame(['unnatural' => 1], $this->score('Hi', 'GREETINGS   Dear, friend')->categories, 'case and whitespace runs');
        $this->assertSame([], $this->score('Hi', 'greetings dearest')->categories);
        $this->assertSame([], $this->score('Hi', 'regreetings dear')->categories);
        $this->assertSame([], $this->score('Hi', 'greetings_dear')->categories);
        $this->assertSame(['unnatural' => 1], $this->score('Hi', '(greetings dear)')->categories);
    }

    public function test_html_is_stripped_before_matching(): void
    {
        $html = '<style>.x{content:"pronto pronto"}</style><p title="pronto pronto" data-x="gold coins">Fine</p><!-- secret door -->';
        $this->assertSame([], $this->score('Hi', null, $html)->categories, 'attributes, styles and comments are not content');
        $this->assertSame(['urgency' => 1], $this->score('Hi', null, '<p>Pronto <b>pronto</b> &amp; go</p>')->categories);
        $this->assertSame(['money' => 1], $this->score('Hi', null, '<p>gold&nbsp;coins</p>')->categories);
    }

    public function test_the_text_part_wins_when_both_parts_are_given(): void
    {
        $s = $this->score('Hi', 'Plain words', '<p>gold coins</p>');
        $this->assertSame([], $s->categories);
    }

    public function test_flagged_phrases_are_capped_at_five_and_unique(): void
    {
        file_put_contents($this->file, json_encode(['categories' => ['unnatural' => ['aa', 'bb', 'cc', 'dd', 'ee', 'ff', 'gg']]]));
        $s = $this->score('Hi', 'aa bb cc dd ee ff gg aa');
        $this->assertCount(5, $s->flagged);
        $this->assertSame(['aa', 'bb', 'cc', 'dd', 'ee'], $s->flagged);
        $this->assertSame(['unnatural' => 8], $s->categories);
    }

    public function test_a_missing_or_broken_list_disables_the_scorer_with_one_warning(): void
    {
        foreach ([sys_get_temp_dir() . '/kipsend-no-such-file.json', ''] as $path) {
            $this->warnings = [];
            $scorer = $this->scorer($path);
            $this->assertNull($scorer->score('Hi', 'gold coins', null));
            $this->assertNull($scorer->score('Hi', 'gold coins', null));
            $this->assertCount(1, $this->warnings, 'warned once, at load');
        }
        file_put_contents($this->file, '{not json');
        $this->warnings = [];
        $this->assertNull($this->scorer()->score('Hi', 'x', null));
        $this->assertCount(1, $this->warnings);
        $this->assertStringNotContainsString($this->file, $this->warnings[0], 'the warning does not leak the path');
    }

    public function test_an_unclosed_script_or_style_swallows_the_rest_as_a_browser_does(): void
    {
        $this->assertSame('hi', PhraseListScorer::plain('<p>hi</p><script>var a = "gold coins";'));
        $this->assertSame('a b', PhraseListScorer::plain('a<style>p{}</style>b<style>p{color:red}'));
    }

    public function test_many_unclosed_tags_are_stripped_quickly(): void
    {
        $html = str_repeat('<script>', 5_000) . str_repeat('<style>', 5_000);
        $started = microtime(true);
        $this->assertSame('', PhraseListScorer::plain($html));
        $this->assertLessThan(1.0, microtime(true) - $started);
    }

    public function test_the_score_object_rejects_nonsense(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ContentScore(101, 'Great');
    }
}

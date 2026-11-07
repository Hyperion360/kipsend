<?php // tests/Dashboard/FmtEdgeCasesTest.php
namespace App\Tests\Dashboard;
use App\Dashboard\Fmt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FmtEdgeCasesTest extends TestCase
{
    public function test_num_groups_thousands_and_tolerates_null_text_and_negatives(): void
    {
        $this->assertSame('0', Fmt::num(null));
        $this->assertSame('1,234,567', Fmt::num(1234567));
        $this->assertSame('1,235', Fmt::num(1234.5), 'half rounds up');
        $this->assertSame('1,000', Fmt::num('1000'));
        $this->assertSame('0', Fmt::num('abc'));
        $this->assertSame('-1,500', Fmt::num(-1500));
        $this->assertSame('0', Fmt::num(''));
        $this->assertSame('0', Fmt::num(-0.4), 'a tiny negative is not shown as minus zero');
    }

    public static function percents(): array
    {
        return [
            'nothing to divide' => [0, 0, 'n/a'], 'negative whole' => [1, -5, 'n/a'], 'zero part' => [0, 10, '0%'], 'all' => [10, 10, '100%'],
            'half' => [1, 2, '50%'], 'third' => [1, 3, '33.33%'], 'two thirds' => [2, 3, '66.67%'], 'trailing zero trimmed' => [1, 4, '25%'],
            'one decimal kept' => [1, 8, '12.5%'], 'tiny rounds to zero' => [1, 100000, '0%'], 'smallest shown' => [1, 10000, '0.01%'],
            'over a hundred' => [3, 2, '150%'], 'huge counts' => [5000000, 10000000, '50%'], 'negative part' => [-1, 4, '-25%'],
        ];
    }

    #[DataProvider('percents')]
    public function test_pct(int $part, int $whole, string $want): void
    {
        $this->assertSame($want, Fmt::pct($part, $whole));
    }

    public function test_label_handles_empty_null_and_multiple_underscores(): void
    {
        $this->assertSame('', Fmt::label(null));
        $this->assertSame('', Fmt::label(''));
        $this->assertSame('Hard bounce', Fmt::label('hard_bounce'));
        $this->assertSame('A  b', Fmt::label('a__b'));
        $this->assertSame(' x', Fmt::label('_x'));
        $this->assertSame('Already Fine', Fmt::label('Already Fine'));
        $this->assertSame('Éclair', Fmt::label('Éclair'), 'a multibyte first letter is left alone, not corrupted');
    }

    public static function tones(): array
    {
        $m = [];
        foreach (['delivered' => 'ok', 'sent' => 'ok', 'active' => 'ok', 'queued' => 'warn', 'deferred' => 'warn', 'pending' => 'warn',
                  'bounced' => 'bad', 'failed' => 'bad', 'expired' => 'bad', 'suppressed' => 'bad', 'complaint' => 'bad', 'disabled' => 'bad',
                  'Delivered' => 'mute', '' => 'mute', 'whatever' => 'mute', 'paused' => 'mute'] as $s => $t) $m["'$s'"] = [$s, $t];
        return $m;
    }

    #[DataProvider('tones')]
    public function test_tone_is_exact_and_case_sensitive_with_a_quiet_default(string $status, string $want): void
    {
        $this->assertSame($want, Fmt::tone($status));
    }

    public function test_rating_and_score_text(): void
    {
        $this->assertSame(['ok', 'warn', 'bad', 'mute', 'mute', 'mute'], array_map(Fmt::ratingTone(...), ['Great', 'Okay', 'Poor', 'great', '', null]));
        $this->assertSame('Not scored', Fmt::scoreText(null, 'Great'));
        $this->assertSame('Not scored', Fmt::scoreText(90, null));
        $this->assertSame('Not scored', Fmt::scoreText(null, null));
        $this->assertSame('Great (92)', Fmt::scoreText(92, 'Great'));
        $this->assertSame('Poor (0)', Fmt::scoreText(0, 'Poor'), 'a zero score is a score');
        $this->assertSame('Okay (7)', Fmt::scoreText('7.9', 'Okay'), 'text is cut to a whole number');
    }

    public function test_check_status_words_carry_meaning_without_colour(): void
    {
        $this->assertSame(['OK', 'ok'], Fmt::check('pass'));
        $this->assertSame(['Warning', 'warn'], Fmt::check('warn'));
        $this->assertSame(['Failing', 'bad'], Fmt::check('fail'));
        $this->assertSame(['Unknown', 'mute'], Fmt::check('unknown'));
        $this->assertSame(['Not checked', 'mute'], Fmt::check(null));
        $this->assertSame(['Not checked', 'mute'], Fmt::check('PASS'));
        $this->assertSame(['Not checked', 'mute'], Fmt::check(''));
    }
}

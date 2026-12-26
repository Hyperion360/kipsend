<?php // tests/Dns/DmarcPolicyTest.php
use App\Dns\DmarcPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DmarcPolicyTest extends TestCase
{
    public function test_tags_ignores_case_and_spaces_and_the_first_occurrence_wins(): void
    {
        $tags = DmarcPolicy::tags(' V=DMARC1 ; P = reject;junk; rua=mailto:a@example.com ;p=none; sp=');

        $this->assertSame(['v' => 'DMARC1', 'p' => 'reject', 'rua' => 'mailto:a@example.com', 'sp' => ''], $tags);
    }

    #[DataProvider('policies')]
    public function test_only_the_three_policy_words_are_a_policy(string $value, bool $policy): void
    {
        $this->assertSame($policy, DmarcPolicy::isPolicy($value));
    }

    /** @return iterable<string,array{string,bool}> */
    public static function policies(): iterable
    {
        yield 'none' => ['none', true];
        yield 'quarantine' => ['quarantine', true];
        yield 'reject, any case' => ['ReJeCt', true];
        yield 'empty' => ['', false];
        yield 'a longer word' => ['rejected', false];
    }

    #[DataProvider('ruas')]
    public function test_a_report_address_has_to_be_written_as_a_uri(string $rua, bool $usable): void
    {
        $this->assertSame($usable, DmarcPolicy::hasReportUri($rua));
    }

    /** @return iterable<string,array{string,bool}> */
    public static function ruas(): iterable
    {
        yield 'mailto' => ['mailto:a@example.com', true];
        yield 'a second entry is enough' => ['a@example.com, mailto:b@example.com', true];
        yield 'https' => ['https://example.com/report', true];
        yield 'bare address' => ['a@example.com', false];
        yield 'scheme with nothing after it' => ['mailto:', false];
        yield 'empty' => ['', false];
    }

    public function test_reports_go_to_the_bounce_domain_unless_a_relay_takes_the_mail(): void
    {
        $this->assertSame('dmarc@bounces.example.com', DmarcPolicy::reportAddress('example.com', 'bounces.example.com', false));
        $this->assertSame('postmaster@example.com', DmarcPolicy::reportAddress('example.com', 'bounces.example.com', true));
        $this->assertSame('v=DMARC1; p=none; rua=mailto:dmarc@bounces.example.com', DmarcPolicy::suggest('dmarc@bounces.example.com'));
    }

    /** @param list<string> $parents */
    #[DataProvider('names')]
    public function test_parents_are_listed_nearest_first_stopping_before_a_single_label(string $name, array $parents): void
    {
        $this->assertSame($parents, DmarcPolicy::parents($name));
    }

    /** @return iterable<string,array{string,list<string>}> */
    public static function names(): iterable
    {
        yield 'a registered name has no parent to ask' => ['example.com', []];
        yield 'one subdomain' => ['mail.example.com', ['example.com']];
        yield 'two levels' => ['a.mail.example.com', ['mail.example.com', 'example.com']];
        yield 'never more than four' => ['a.b.c.d.e.f.example.com', ['b.c.d.e.f.example.com', 'c.d.e.f.example.com', 'd.e.f.example.com', 'e.f.example.com']];
    }
}

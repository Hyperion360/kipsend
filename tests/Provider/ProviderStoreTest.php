<?php // tests/Provider/ProviderStoreTest.php
namespace App\Tests\Provider;
use App\Provider\ProviderStore;
use App\Tests\Ops\OpsTestCase;

final class ProviderStoreTest extends OpsTestCase
{
    public function test_record_overwrites_and_all_returns_latest(): void
    {
        $s = new ProviderStore($this->db);
        $s->record('last_error', 'bad signature');
        $s->record('last_error', 'topic mismatch');
        $this->assertSame('topic mismatch', $s->all()['last_error']['value']);
    }


    public function test_a_long_status_value_is_cut_between_characters(): void
    {
        $s = new ProviderStore($this->db);
        $s->record('last_error', 'x' . str_repeat('é', 300));
        $value = $s->all()['last_error']['value'];
        $this->assertTrue(mb_check_encoding($value, 'UTF-8'));
        $this->assertSame(499, strlen($value));
    }
}

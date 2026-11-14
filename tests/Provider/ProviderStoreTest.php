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
}

<?php // tests/Dashboard/TableActionsTest.php
namespace App\Tests\Dashboard;

/** A phone shows the first two columns of a wide table, so a row's button sits beside its name. */
final class TableActionsTest extends DashboardTestCase
{
    public function test_domains_and_webhooks_put_the_button_in_the_second_column(): void
    {
        $this->db->query("INSERT INTO webhooks (url, secret, events, active, created_at) VALUES ('https://app.example.com/hook', 'x', 'message.delivered', 1, '2026-12-01 00:00:00')");
        foreach (['/domains' => '/domains/', '/webhooks' => '/webhooks/disable/'] as $page => $action) {
            $body = $this->ok($this->admin->get($page));
            preg_match('~<tbody>.*?<tr[^>]*>(.*?)</tr>~s', $body, $row);
            preg_match_all('~<(th|td)[^>]*>(.*?)</\1>~s', $row[1], $cells);
            $this->assertStringContainsString('<form method="post" action="' . $action, $cells[2][1], $page);
            preg_match('~<thead>.*?</thead>~s', $body, $head);
            $this->assertMatchesRegularExpression('~<tr><th scope="col">[^<]+</th><th scope="col"><span class="ks-sr">Actions?</span></th>~', $head[0], $page);
        }
    }
}

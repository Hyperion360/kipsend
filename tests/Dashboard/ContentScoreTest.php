<?php // tests/Dashboard/ContentScoreTest.php
namespace App\Tests\Dashboard;

final class ContentScoreTest extends DashboardTestCase
{
    private function score(int $id, int $score, string $rating, string $cats = '{"urgency":2}'): void
    {
        $this->db->query('UPDATE messages SET spam_score = ?, spam_rating = ?, spam_categories = ? WHERE id = ?', [$score, $rating, $cats, $id]);
    }

    public function test_the_list_shows_a_text_badge_per_row(): void
    {
        $a = $this->seedMessage('pub-a', 'a@dest.test');
        $this->seedMessage('pub-b', 'b@dest.test', 'delivered', '2026-11-02 10:00:00');
        $this->score($a, 31, 'Poor');
        $body = $this->ok($this->admin->get('/messages'));
        $this->assertStringContainsString('<th scope="col">Content</th>', $body);
        $this->assertMatchesRegularExpression('~ks-badge--bad">Poor \(31\)</span>~', $body);
        $this->assertMatchesRegularExpression('~ks-badge--mute">Not scored</span>~', $body);
    }

    public function test_the_detail_shows_score_rating_and_category_counts_but_no_phrases(): void
    {
        $a = $this->seedMessage('pub-a', 'a@dest.test');
        $this->score($a, 88, 'Okay', '{"urgency":2,"money":1}');
        $body = $this->ok($this->admin->get('/messages/show/pub-a'));
        $this->assertStringContainsString('Content score', $body);
        $this->assertMatchesRegularExpression('~ks-badge--warn">Okay \(88\)</span>~', $body);
        $this->assertStringContainsString('Urgency: 2', $body);
        $this->assertStringContainsString('Money: 1', $body);
    }

    public function test_the_detail_of_an_unscored_message_says_so(): void
    {
        $this->seedMessage('pub-a', 'a@dest.test');
        $this->assertStringContainsString('Not scored', $this->ok($this->admin->get('/messages/show/pub-a')));
    }

    public function test_create_form_offers_the_policy_and_threshold(): void
    {
        $body = $this->ok($this->admin->get('/keys'));
        $this->assertStringContainsString('name="spam_policy"', $body);
        $this->assertStringContainsString('name="spam_min_score"', $body);
        $this->assertStringContainsString('<option value="block">', $body);
    }

    public function test_create_form_starts_at_the_defaults(): void
    {
        $body = $this->ok($this->admin->get('/keys'));
        $this->assertMatchesRegularExpression('~<option value="off" selected>Off</option>\s*<option value="warn">Warn</option>\s*<option value="block">Block</option>\s*</select>~', $body);
        $this->assertStringContainsString('name="daily_limit" value="200"', $body);
        $this->assertStringContainsString('name="spam_min_score" value="40"', $body);
    }

    public function test_both_policy_forms_explain_a_refusal_the_same_way(): void
    {
        $this->key('Busy');
        foreach ([['/keys/create', ['name' => 'n', 'daily_limit' => '5', 'spam_policy' => 'shout']], ['/keys/spam/1', ['spam_policy' => 'shout', 'spam_min_score' => '5']]] as [$path, $data]) {
            $this->admin->postWithToken($path, $data);
            $this->assertStringContainsString('The content policy must be Off, Warn or Block, with a minimum score from 0 to 100.', $this->ok($this->admin->get('/keys')), $path);
        }
    }

    public function test_creating_a_key_with_a_policy_stores_it(): void
    {
        $r = $this->admin->postWithToken('/keys/create', ['name' => 'Mailer', 'daily_limit' => '50', 'spam_policy' => 'block', 'spam_min_score' => '70']);
        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('minimum score 70', $r->body);
        $row = $this->db->one('SELECT spam_policy, spam_min_score FROM api_keys');
        $this->assertSame(['block', 70], [$row['spam_policy'], (int) $row['spam_min_score']]);
    }

    public function test_creating_a_key_without_a_policy_defaults_to_off(): void
    {
        $this->admin->postWithToken('/keys/create', ['name' => 'Plain', 'daily_limit' => '50']);
        $row = $this->db->one('SELECT spam_policy, spam_min_score FROM api_keys');
        $this->assertSame(['off', 40], [$row['spam_policy'], (int) $row['spam_min_score']]);
    }

    public function test_bad_policy_input_is_refused(): void
    {
        foreach ([['spam_policy' => 'shout'], ['spam_policy' => 'warn', 'spam_min_score' => '101'], ['spam_policy' => 'warn', 'spam_min_score' => 'x']] as $bad) {
            $this->assertSame(302, $this->admin->postWithToken('/keys/create', ['name' => 'n', 'daily_limit' => '5'] + $bad)->status);
        }
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM api_keys')['n']);
    }

    public function test_an_admin_can_change_a_keys_policy_and_the_row_shows_it(): void
    {
        $this->key('Busy');
        $this->assertSame(302, $this->admin->postWithToken('/keys/spam/1', ['spam_policy' => 'warn', 'spam_min_score' => '55'])->status);
        $row = $this->db->one('SELECT spam_policy, spam_min_score FROM api_keys');
        $this->assertSame(['warn', 55], [$row['spam_policy'], (int) $row['spam_min_score']]);
        $list = $this->ok($this->admin->get('/keys'));
        $this->assertStringContainsString('<option value="warn" selected>', $list);
        $this->assertStringContainsString('value="55"', $list);
        $this->admin->postWithToken('/keys/spam/1', ['spam_policy' => 'nonsense', 'spam_min_score' => '10']);
        $this->assertSame('warn', $this->db->one('SELECT spam_policy FROM api_keys')['spam_policy'], 'a bad value changes nothing');
    }

    public function test_the_policy_form_is_closed_to_members_guests_and_missing_tokens(): void
    {
        $this->key('Busy');
        $data = ['spam_policy' => 'block', 'spam_min_score' => '90'];
        $this->assertSame(403, $this->member->postWithToken('/keys/spam/1', $data)->status);
        $this->assertSame(302, $this->guest->post('/keys/spam/1', $data)->status);
        $this->assertSame(403, $this->admin->post('/keys/spam/1', $data)->status);
        $this->assertSame('off', $this->db->one('SELECT spam_policy FROM api_keys')['spam_policy']);
    }
}

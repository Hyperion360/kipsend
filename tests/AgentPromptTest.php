<?php
namespace App\Tests;

use PHPUnit\Framework\TestCase;

final class AgentPromptTest extends TestCase
{
    private function block(): string
    {
        $doc = (string) file_get_contents(dirname(__DIR__) . '/docs/agent-prompt.md');
        $this->assertSame(2, preg_match_all('/^````?[a-z]*$/m', $doc), 'exactly one fenced block');
        preg_match('/^(````?)[a-z]*\n(.*?)^\1$/ms', $doc, $m);
        return $m[2] ?? '';
    }

    public function test_the_prompt_names_what_an_integration_needs(): void
    {
        $block = $this->block();
        foreach (['KIPSEND_URL', 'KIPSEND_API_KEY', '/v1/send', 'Authorization: Bearer', 'Idempotency-Key', 'X-Kipsend-Signature', 'X-Kipsend-Timestamp'] as $needle) {
            $this->assertStringContainsString($needle, $block);
        }
    }

    public function test_every_api_path_in_the_prompt_is_documented(): void
    {
        $api = (string) file_get_contents(dirname(__DIR__) . '/docs/api.md');
        preg_match_all('~/v1/[a-z_]+(?:/\{id\})?~', $this->block(), $m);
        $this->assertNotEmpty($m[0]);
        foreach (array_unique($m[0]) as $path) $this->assertStringContainsString($path, $api);
    }

    public function test_readme_and_integration_guide_link_to_it(): void
    {
        $this->assertStringContainsString('](docs/agent-prompt.md)', (string) file_get_contents(dirname(__DIR__) . '/README.md'));
        $this->assertStringContainsString('](agent-prompt.md)', (string) file_get_contents(dirname(__DIR__) . '/docs/integration.md'));
    }
}

<?php

namespace Tests\Unit;

use App\Services\SubAgentResume;
use Tests\TestCase;

class SubAgentResumeTest extends TestCase
{
    public function test_resume_command_contains_conversation_and_background(): void
    {
        $this->assertSame(
            'pd subagent:run --conversation-id=abc-123 --prompt="<follow-up>" --background',
            SubAgentResume::command('abc-123')
        );
        $this->assertSame(
            'pd subagent:run --conversation-id=abc-123 --prompt="<follow-up>"',
            SubAgentResume::command('abc-123', false)
        );
    }

    public function test_same_provider_switch_is_allowed(): void
    {
        $this->assertNull(SubAgentResume::providerSwitchError('claude_code', 'opus-55-max', 'claude_code'));
    }

    public function test_other_provider_switch_is_refused_with_clear_message(): void
    {
        $error = SubAgentResume::providerSwitchError('claude_code', 'oc-glm-53-max', 'opencode');

        $this->assertNotNull($error);
        $this->assertStringContainsString("agent 'oc-glm-53-max'", $error);
        $this->assertStringContainsString("provider 'opencode'", $error);
        $this->assertStringContainsString("uses 'claude_code'", $error);
    }

    public function test_prompt_without_history_is_unchanged(): void
    {
        $this->assertSame('Fix it', SubAgentResume::promptWithHistory([], 'Fix it'));
        $this->assertSame('Fix it', SubAgentResume::promptWithHistory([
            ['role' => 'assistant', 'text' => '   '],
        ], 'Fix it'));
    }

    public function test_prompt_with_history_lists_turns_before_the_prompt(): void
    {
        $prompt = SubAgentResume::promptWithHistory([
            ['role' => 'user', 'text' => 'Write a poem'],
            ['role' => 'assistant', 'text' => 'Roses are red'],
        ], 'Make it longer');

        $this->assertStringStartsWith("<previous-conversation>\n", $prompt);
        $this->assertStringContainsString("[User]\nWrite a poem\n\n[Assistant]\nRoses are red", $prompt);
        $this->assertStringEndsWith("</previous-conversation>\n\nMake it longer", $prompt);
    }

    public function test_long_history_keeps_the_newest_part(): void
    {
        $prompt = SubAgentResume::promptWithHistory([
            ['role' => 'user', 'text' => 'OLD ' . str_repeat('a', 500)],
            ['role' => 'assistant', 'text' => str_repeat('b', 50) . ' NEWEST'],
        ], 'Next', 100);

        $this->assertStringContainsString('[earlier messages omitted]', $prompt);
        $this->assertStringNotContainsString('OLD', $prompt);
        $this->assertStringContainsString('NEWEST', $prompt);
    }
}

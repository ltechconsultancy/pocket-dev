<?php

namespace App\Services;

/**
 * Small, pure helpers for resuming a finished sub-agent conversation.
 *
 * Kept free of database access so the formatting rules are unit-testable.
 */
class SubAgentResume
{
    /** Max characters of earlier conversation inlined when a CLI session cannot be resumed. */
    public const MAX_HISTORY_CHARS = 40000;

    /**
     * Ready-to-run command that continues a sub-agent conversation.
     */
    public static function command(string $conversationUuid, bool $background = true): string
    {
        return "pd subagent:run --conversation-id={$conversationUuid} --prompt=\"<follow-up>\""
            . ($background ? ' --background' : '');
    }

    /**
     * Error message for resuming with an agent of another provider, or null when allowed.
     *
     * A provider keeps its own session (Claude Code, Codex, OpenCode, Cursor Agent) or its
     * own message format, so a conversation stays with its provider. The agent itself may
     * change (other model or settings) as long as the provider is the same.
     */
    public static function providerSwitchError(string $currentProvider, string $agentSlug, string $agentProvider): ?string
    {
        if ($currentProvider === $agentProvider) {
            return null;
        }

        return "Cannot resume this conversation with agent '{$agentSlug}': it uses provider '{$agentProvider}', "
            . "the conversation uses '{$currentProvider}'. Resume with the same agent (omit --agent) "
            . "or another agent of provider '{$currentProvider}', or start a new sub-agent.";
    }

    /**
     * Prompt for a CLI provider that has no session to resume (for example the first run
     * failed before the CLI reported a session id): the earlier turns are sent along, so the
     * agent still has the context.
     *
     * @param array<int, array{role: string, text: string}> $turns Earlier messages, oldest first
     */
    public static function promptWithHistory(array $turns, string $prompt, int $maxChars = self::MAX_HISTORY_CHARS): string
    {
        $parts = [];
        foreach ($turns as $turn) {
            $text = trim((string) ($turn['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $role = ($turn['role'] ?? '') === 'user' ? 'User' : 'Assistant';
            $parts[] = "[{$role}]\n{$text}";
        }

        if ($parts === []) {
            return $prompt;
        }

        $history = implode("\n\n", $parts);
        if (mb_strlen($history) > $maxChars) {
            $history = "[earlier messages omitted]\n…" . mb_substr($history, -$maxChars);
        }

        return "<previous-conversation>\n"
            . "This conversation is being resumed, but the earlier session could not be restored. "
            . "These are the earlier messages, for context:\n\n"
            . $history
            . "\n</previous-conversation>\n\n"
            . $prompt;
    }
}

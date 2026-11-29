<?php

namespace App\Services;

use App\Jobs\ProcessConversationStream;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\SubAgentTask;
use App\Services\Providers\AbstractCliProvider;
use App\Tools\ExecutionContext;
use App\Tools\ToolResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Encapsulates the logic for spawning a sub-agent conversation.
 *
 * Used by both SubAgentTool (generic slug-based dispatch) and AgentTool
 * (per-agent native tool calls). Supports foreground and background modes,
 * as well as resuming an existing conversation.
 */
class SubAgentRunner
{
    /**
     * Optional hook called as soon as a task exists, before a foreground wait.
     * The CLI uses it to print the task id up front, so it survives the wait
     * being killed (Bash timeout, or the parent interrupted by a queued message).
     *
     * @var (callable(SubAgentTask, Conversation): void)|null
     */
    public $onTaskStarted = null;

    public function __construct(
        private readonly ConversationFactory $factory,
        private readonly StreamManager $streamManager,
    ) {}

    /**
     * Run an agent with the given prompt.
     *
     * @param Agent           $agent          The agent to spawn
     * @param string          $prompt         The task/prompt to send
     * @param bool            $isBackground   Return immediately (background) or wait (foreground)
     * @param ExecutionContext $context        Caller's execution context
     * @param string|null     $conversationId Existing conversation UUID to resume (optional)
     */
    public function run(
        Agent $agent,
        string $prompt,
        bool $isBackground,
        ExecutionContext $context,
        ?string $conversationId = null,
    ): ToolResult {
        $workspace = $context->getWorkspace() ?? $agent->workspace;
        $workspaceId = $workspace?->id;
        $workingDirectory = $context->workingDirectory;

        try {
            if ($conversationId !== null) {
                return $this->resume($agent, $prompt, $isBackground, $context, $conversationId, $workspaceId);
            }

            return $this->spawn($agent, $prompt, $isBackground, $context, $workspaceId, $workingDirectory);
        } catch (\Throwable $e) {
            Log::error('SubAgentRunner: failed to start sub-agent', [
                'agent' => $agent->slug,
                'error' => $e->getMessage(),
            ]);
            return ToolResult::error('Failed to start sub-agent: ' . $e->getMessage());
        }
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    private function spawn(
        Agent $agent,
        string $prompt,
        bool $isBackground,
        ExecutionContext $context,
        ?string $workspaceId,
        string $workingDirectory,
    ): ToolResult {
        [$conversation, $task] = DB::transaction(function () use ($agent, $workingDirectory, $workspaceId, $prompt, $context, $isBackground) {
            $conversation = $this->factory->createFromAgent(
                $agent,
                $workingDirectory,
                $workspaceId,
                'Subagent: ' . Str::limit($prompt, 60)
            );

            $task = SubAgentTask::create([
                'parent_conversation_uuid' => $context->conversationUuid,
                'child_conversation_uuid' => $conversation->uuid,
                'agent_id' => $agent->id,
                'prompt' => $prompt,
                'is_background' => $isBackground,
            ]);

            return [$conversation, $task];
        });

        // Initialize the Redis stream (outside transaction)
        $this->streamManager->startStream($conversation->uuid, [
            'model' => $conversation->model,
            'provider' => $conversation->provider_type,
            'subagent_task_id' => $task->id,
        ]);

        // Mark as processing BEFORE dispatching so waitForCompletion doesn't see
        // the initial 'idle' status and return prematurely before the job starts.
        $conversation->startProcessing();

        ProcessConversationStream::dispatch($conversation->uuid, $prompt);
        $this->notifyStarted($task, $conversation);

        Log::info('SubAgentRunner: task started', [
            'task_id' => $task->id,
            'parent_conversation' => $context->conversationUuid,
            'child_conversation' => $conversation->uuid,
            'agent' => $agent->slug,
            'background' => $isBackground,
        ]);

        if ($isBackground) {
            $jsonOutput = json_encode([
                'task_id' => $task->id,
                'conversation_uuid' => $conversation->uuid,
                'conversation_id' => $conversation->uuid,
                'status' => 'running',
                'agent' => $agent->slug,
                'provider' => $agent->provider,
                'model' => $conversation->model,
                'resume_command' => SubAgentResume::command($conversation->uuid),
                'message' => "Background sub-agent started. Its result is delivered to this conversation automatically as a <subagent-notification> message when it finishes (also if your turn has ended by then). No need to poll; use SubAgentOutput with task_id '{$task->id}' only to peek early. Use SubAgentCancel to stop it. After it finishes you can continue it with its full context via resume_command.",
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

            $endTurnMessage = "Background sub-agent started (task `{$task->id}`, agent `{$agent->slug}`). "
                . "Its result will be delivered to this conversation automatically when it finishes.";

            return ToolResult::successEndTurn($jsonOutput, $endTurnMessage);
        }

        return $this->waitForCompletion($task, $conversation);
    }

    /**
     * Resume an existing (finished) sub-agent conversation by adding a new user message.
     *
     * The child keeps its full context: CLI providers continue their own session
     * (Claude Code / Cursor Agent `--resume`, OpenCode `-s`, Codex resume), API providers
     * rebuild the history from the database. A CLI conversation without a stored session
     * gets the earlier messages sent along instead. The agent may differ from the original
     * one as long as the provider is the same (its model and settings are then applied).
     */
    private function resume(
        Agent $agent,
        string $prompt,
        bool $isBackground,
        ExecutionContext $context,
        string $conversationId,
        ?string $workspaceId,
    ): ToolResult {
        if (empty($context->conversationUuid)) {
            return ToolResult::error('Resuming a sub-agent needs the parent conversation (POCKETDEV_CONVERSATION_UUID). '
                . 'Run it from inside the PocketDev conversation that started the sub-agent.');
        }

        $conversation = Conversation::where('uuid', $conversationId)
            ->when($workspaceId, fn($q) => $q->where('workspace_id', $workspaceId))
            ->first();

        if (!$conversation) {
            return ToolResult::error("Conversation '{$conversationId}' not found or not in this workspace.");
        }

        // Only the conversation that spawned the sub-agent may resume it
        $previousTask = SubAgentTask::where('parent_conversation_uuid', $context->conversationUuid)
            ->where('child_conversation_uuid', $conversation->uuid)
            ->orderByDesc('created_at')
            ->first();

        if (!$previousTask) {
            return ToolResult::error("Conversation '{$conversationId}' was not spawned by this conversation.");
        }

        if ($conversation->status === Conversation::STATUS_PROCESSING || $this->streamManager->isStreaming($conversation->uuid)) {
            return ToolResult::error("Conversation '{$conversationId}' is still running (task {$previousTask->id}). "
                . "Send it a message with: pd subagent:message --task-id={$previousTask->id} --prompt=\"...\", "
                . 'or wait for its result.');
        }

        if ($conversation->agent_id !== $agent->id) {
            $switchError = SubAgentResume::providerSwitchError((string) $conversation->provider_type, $agent->slug, (string) $agent->provider);
            if ($switchError !== null) {
                return ToolResult::error($switchError);
            }
            $this->applyAgent($conversation, $agent);
        }

        $notes = [];
        $dispatchPrompt = $prompt;
        if ($this->needsHistoryFallback($conversation)) {
            $dispatchPrompt = SubAgentResume::promptWithHistory($this->historyTurns($conversation), $prompt);
            $notes[] = 'No provider session was stored for this conversation; the earlier messages are sent along with the prompt.';
        }

        $taskData = [
            'parent_conversation_uuid' => $context->conversationUuid,
            'child_conversation_uuid' => $conversation->uuid,
            'agent_id' => $agent->id,
            'prompt' => $prompt,
            'is_background' => $isBackground,
        ];
        if (SubAgentTask::supportsStartSequence()) {
            $taskData['start_sequence'] = (int) $conversation->messages()->max('sequence');
        }

        // Create a new task linked to this resumed conversation
        $task = SubAgentTask::create($taskData);

        // Re-initialise the stream for this turn
        $this->streamManager->startStream($conversation->uuid, [
            'model' => $conversation->model,
            'provider' => $conversation->provider_type,
            'subagent_task_id' => $task->id,
        ]);

        // Mark as processing before dispatch to prevent premature idle detection
        $conversation->startProcessing();

        ProcessConversationStream::dispatch($conversation->uuid, $dispatchPrompt);
        $this->notifyStarted($task, $conversation);

        Log::info('SubAgentRunner: conversation resumed', [
            'task_id' => $task->id,
            'previous_task_id' => $previousTask->id,
            'parent_conversation' => $context->conversationUuid,
            'child_conversation' => $conversation->uuid,
            'agent' => $agent->slug,
            'background' => $isBackground,
            'history_fallback' => $dispatchPrompt !== $prompt,
        ]);

        if ($isBackground) {
            $jsonOutput = json_encode(array_filter([
                'task_id' => $task->id,
                'resumed' => true,
                'previous_task_id' => $previousTask->id,
                'conversation_uuid' => $conversation->uuid,
                'conversation_id' => $conversation->uuid,
                'status' => 'running',
                'agent' => $agent->slug,
                'provider' => $conversation->provider_type,
                'model' => $conversation->model,
                'resume_command' => SubAgentResume::command($conversation->uuid),
                'notes' => $notes ?: null,
                'message' => "Resumed sub-agent conversation {$conversation->uuid} (new task {$task->id}) with its full context. "
                    . 'Its result is delivered to this conversation automatically as a <subagent-notification> message when it finishes.',
            ], fn ($v) => $v !== null), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

            $endTurnMessage = "Resumed sub-agent (task `{$task->id}`, agent `{$agent->slug}`, conversation `{$conversation->uuid}`). "
                . 'Its result will be delivered to this conversation automatically when it finishes.';

            return ToolResult::successEndTurn($jsonOutput, $endTurnMessage);
        }

        return $this->waitForCompletion($task, $conversation, true);
    }

    /**
     * Switch a conversation to another agent of the same provider: its model and settings
     * apply from now on; the provider session (context) stays.
     */
    private function applyAgent(Conversation $conversation, Agent $agent): void
    {
        $modelChanged = $conversation->model !== $agent->model;

        $conversation->update([
            'agent_id' => $agent->id,
            'model' => $agent->model,
            'response_level' => $agent->response_level,
            'reasoning_config' => $agent->reasoning_config,
        ]);

        if ($modelChanged) {
            try {
                $conversation->update(['context_window_size' => null]);
                $conversation->unsetRelation('agent');
                $conversation->ensureContextWindowSize();
            } catch (\Throwable $e) {
                Log::debug('SubAgentRunner: context window update after agent switch failed', ['error' => $e->getMessage()]);
            }
        }
    }

    /**
     * CLI providers keep the history in their own session. Without a stored session id the
     * CLI would start fresh, so the earlier messages have to be sent along.
     */
    private function needsHistoryFallback(Conversation $conversation): bool
    {
        if (!empty($conversation->provider_session_id) || !$conversation->hasMessages()) {
            return false;
        }

        try {
            return app(ProviderFactory::class)->make((string) $conversation->provider_type) instanceof AbstractCliProvider;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array<int, array{role: string, text: string}>
     */
    private function historyTurns(Conversation $conversation): array
    {
        return $conversation->messages()
            ->whereIn('role', ['user', 'assistant'])
            ->orderBy('sequence')
            ->get()
            ->map(fn ($m) => ['role' => $m->role, 'text' => $m->getTextContent()])
            ->all();
    }

    private function notifyStarted(SubAgentTask $task, Conversation $conversation): void
    {
        if ($this->onTaskStarted === null) {
            return;
        }
        try {
            ($this->onTaskStarted)($task, $conversation);
        } catch (\Throwable $e) {
            Log::warning('SubAgentRunner: onTaskStarted hook failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Poll the conversation until it reaches a terminal state.
     *
     * There is no hard limit by default (config ai.subagent.foreground_max_wait_seconds,
     * 0 = unlimited). Whatever ends the wait early (a Bash timeout in the calling CLI, a
     * queued user message that interrupts the parent, the optional limit) does NOT lose the
     * result: if nobody claims it here, NotifyParentOfSubAgentCompletion pushes it into
     * the parent conversation when the sub-agent finishes.
     */
    private function waitForCompletion(SubAgentTask $task, Conversation $conversation, bool $resumed = false): ToolResult
    {
        $resumeCommand = SubAgentResume::command($conversation->uuid);

        $maxWaitSeconds = (int) config('ai.subagent.foreground_max_wait_seconds', 0);
        $pollIntervalMicroseconds = 1_000_000; // 1 second
        $startTime = time();

        while ($maxWaitSeconds <= 0 || time() - $startTime < $maxWaitSeconds) {
            $conversation->refresh();

            $isDone = in_array($conversation->status, [Conversation::STATUS_IDLE, Conversation::STATUS_ARCHIVED], true);
            $isFailed = $conversation->status === Conversation::STATUS_FAILED;

            if ($isDone || $isFailed) {
                // Claim the result so the parent is not notified a second time.
                // Losing the claim only means a notification was already sent.
                $task->claimDelivery('result_delivered_at');
                $task->unsetRelation('childConversation');
            }

            if ($isDone) {
                $output = $task->collectOutput();
                return ToolResult::success(json_encode(array_filter([
                    'task_id' => $task->id,
                    'resumed' => $resumed ?: null,
                    'conversation_uuid' => $conversation->uuid,
                    'conversation_id' => $conversation->uuid,
                    'status' => 'completed',
                    'output' => $output,
                    'resume_command' => $resumeCommand,
                ], fn ($v) => $v !== null), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            }

            if ($isFailed) {
                $error = $task->getError();
                return ToolResult::error("Sub-agent task '{$task->id}' failed: {$error}\n"
                    . "Conversation: {$conversation->uuid}. Continue it with its context: {$resumeCommand}");
            }

            usleep($pollIntervalMicroseconds);
        }

        return ToolResult::success(json_encode([
            'task_id' => $task->id,
            'conversation_uuid' => $conversation->uuid,
            'conversation_id' => $conversation->uuid,
            'status' => 'running',
            'message' => "Stopped waiting after {$maxWaitSeconds} seconds; the sub-agent keeps running. "
                . 'Its result will be delivered to this conversation automatically when it finishes.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}

<?php

namespace App\Console\Commands;

use App\Models\SubAgentTask;
use App\Services\CursorFollowUpPrompt;
use App\Services\CursorFollowUpQueue;
use App\Services\StreamManager;
use App\Tools\SubAgentTool;
use Illuminate\Console\Command;

/**
 * Send a message to a sub-agent.
 *
 * Running: uses the same follow-up queue as the chat UI: Claude Code and Cursor Agent
 * get it as soon as no tool is in flight ("This prompt was added mid stream: ...");
 * OpenCode gets it right after its current answer.
 *
 * Finished (completed, failed or cancelled): the conversation is resumed with its full
 * context as a new task, exactly like `pd subagent:run --task-id=<id>`. Background by
 * default (the result arrives as a notification); --wait waits for it.
 */
class SubAgentMessageCommand extends Command
{
    protected $signature = 'subagent:message
        {--task-id= : The task UUID returned by subagent:run}
        {--prompt= : The message to send to the sub-agent}
        {--wait : When the task has finished and is resumed: wait for the result (default: background)}';

    protected $description = 'Send a message to a sub-agent: mid-stream when running, resumes it when finished';

    public function handle(CursorFollowUpQueue $queue, StreamManager $streamManager): int
    {
        $taskId = trim((string) $this->option('task-id'));
        $prompt = trim((string) $this->option('prompt'));

        if ($taskId === '' || $prompt === '') {
            return $this->fail_('--task-id and --prompt are required');
        }

        $task = SubAgentTask::with('childConversation')->find($taskId);
        if (!$task) {
            return $this->fail_("Sub-agent task '{$taskId}' not found.");
        }

        // Only the conversation that spawned the sub-agent may message it.
        $parentUuid = getenv('POCKETDEV_CONVERSATION_UUID') ?: null;
        if ($parentUuid && $task->parent_conversation_uuid !== $parentUuid) {
            return $this->fail_("Task '{$taskId}' was not spawned by this conversation.");
        }

        $conversation = $task->childConversation;
        if (!$conversation) {
            return $this->fail_("Sub-agent task '{$taskId}' has no conversation yet. Try again in a moment.");
        }

        if (!$streamManager->isStreaming($conversation->uuid)) {
            return $this->resume($task, $prompt);
        }

        if ($task->cancelled_at) {
            return $this->fail_("Task '{$taskId}' was cancelled and is still stopping. Try again in a moment.");
        }

        if (!CursorFollowUpPrompt::supports((string) $conversation->provider_type)) {
            return $this->fail_("Provider '{$conversation->provider_type}' does not support mid-stream messages. "
                . 'Wait until the sub-agent has finished; then this command resumes it with your message.');
        }

        $item = $queue->enqueue($conversation->uuid, $prompt);

        $interrupts = CursorFollowUpPrompt::interruptsRun((string) $conversation->provider_type);

        $this->outputJson([
            'success' => true,
            'task_id' => $task->id,
            'conversation_uuid' => $conversation->uuid,
            'queued' => $item,
            'pending_messages' => count($queue->list($conversation->uuid)),
            'delivery' => $interrupts
                ? 'Delivered as soon as the sub-agent has no tool running.'
                : 'Delivered right after the sub-agent finishes its current answer.',
        ]);

        return Command::SUCCESS;
    }

    /**
     * The task is not running any more: continue its conversation as a new task.
     */
    private function resume(SubAgentTask $task, string $prompt): int
    {
        $tool = new SubAgentTool();
        $result = $tool->execute([
            'task_id' => $task->id,
            'prompt' => $prompt,
            'background' => !$this->option('wait'),
        ], SubAgentRunCommand::contextFromEnvironment());

        if ($result->isError()) {
            return $this->fail_($result->output);
        }

        $data = json_decode($result->output, true);
        if (!is_array($data)) {
            $data = ['output' => $result->output];
        }

        $this->outputJson([
            'success' => true,
            'resumed' => true,
            'previous_task_id' => $task->id,
            'previous_status' => $task->cancelled_at ? 'cancelled' : $task->getStatus(),
        ] + $data + [
            'delivery' => 'The task had finished, so its conversation was resumed with your message and full context (new task_id). '
                . ($this->option('wait') ? '' : 'The result arrives automatically as a <subagent-notification> message.'),
        ]);

        return Command::SUCCESS;
    }

    private function fail_(string $message): int
    {
        $this->outputJson(['success' => false, 'error' => $message]);

        return Command::FAILURE;
    }

    private function outputJson(array $data): void
    {
        $this->output->writeln(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}

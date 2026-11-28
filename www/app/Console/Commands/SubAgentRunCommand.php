<?php

namespace App\Console\Commands;

use App\Models\Session;
use App\Models\Workspace;
use App\Tools\ExecutionContext;
use App\Tools\SubAgentTool;
use Illuminate\Console\Command;

class SubAgentRunCommand extends Command
{
    protected $signature = 'subagent:run
        {--agent= : Agent slug or UUID (optional when resuming: defaults to the conversation\'s agent)}
        {--prompt= : The task/prompt to send to the sub-agent}
        {--background : Return immediately with a task ID (default: wait for completion)}
        {--conversation-id= : Resume this finished sub-agent conversation (UUID) with its full context}
        {--task-id= : Resume the conversation of this earlier sub-agent task (UUID)}';

    protected $description = 'Spawn a child PocketDev agent to handle a task, or resume a finished one';

    public function handle(): int
    {
        $tool = new SubAgentTool();

        // Print the task id before a foreground wait starts (on stderr, so stdout
        // stays clean JSON). If the wait gets killed, the agent still knows which
        // task is running; the result is then delivered as a notification.
        if (!$this->option('background')) {
            $resuming = $this->option('conversation-id') || $this->option('task-id');
            $tool->onTaskStarted = function ($task, $conversation) use ($resuming) {
                fwrite(STDERR, 'Sub-agent task ' . $task->id . ($resuming ? ' resumed' : ' started')
                    . " (conversation {$conversation->uuid}). "
                    . "Waiting for the result. If this wait is interrupted, the sub-agent keeps running "
                    . "and its result is delivered to this conversation automatically.\n");
            };
        }

        $input = [
            'agent' => $this->option('agent') ?? '',
            'prompt' => $this->option('prompt') ?? '',
            'background' => $this->option('background'),
            'conversation_id' => $this->option('conversation-id') ?? '',
            'task_id' => $this->option('task-id') ?? '',
        ];

        $context = self::contextFromEnvironment();

        $result = $tool->execute($input, $context);

        $this->outputJson($result->toArray());

        return $result->isError() ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Execution context of the calling PocketDev conversation, from the environment
     * that PocketDev sets for its agents' shell commands.
     */
    public static function contextFromEnvironment(): ExecutionContext
    {
        $sessionId = getenv('POCKETDEV_SESSION_ID') ?: null;
        $workspaceId = getenv('POCKETDEV_WORKSPACE_ID') ?: null;

        return new ExecutionContext(
            getcwd() ?: '/var/www',
            workspace: $workspaceId ? Workspace::find($workspaceId) : null,
            session: $sessionId ? Session::find($sessionId) : null,
            conversationUuid: getenv('POCKETDEV_CONVERSATION_UUID') ?: null,
        );
    }

    private function outputJson(array $data): void
    {
        $this->output->writeln(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}

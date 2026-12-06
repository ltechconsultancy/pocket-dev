<?php

namespace Tests\Feature;

use App\Jobs\ProcessConversationStream;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\SubAgentTask;
use App\Services\StreamManager;
use App\Tools\ExecutionContext;
use App\Tools\SubAgentTool;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * Resuming a finished sub-agent (SubAgentTool -> SubAgentRunner::resume).
 *
 * The real migrations are PostgreSQL-only, so this test builds the few tables it needs
 * in the SQLite test database itself. Queue and the Redis stream manager are faked.
 */
class SubAgentResumeFlowTest extends TestCase
{
    private const PARENT = '11111111-1111-4111-8111-111111111111';

    /** @var array<int, string> conversation uuids that streamManager reports as streaming */
    private array $streaming = [];

    protected function setUp(): void
    {
        parent::setUp();

        // NEVER run against a real database: the container environment sets
        // DB_CONNECTION=pgsql, which overrides phpunit.xml. Force in-memory SQLite.
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        \Illuminate\Support\Facades\DB::purge('sqlite');
        if (\Illuminate\Support\Facades\DB::connection()->getDriverName() !== 'sqlite'
            || \Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Refusing to run outside an in-memory SQLite database.');
        }

        Schema::create('agents', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('workspace_id')->nullable();
            $t->string('name');
            $t->string('slug');
            $t->string('provider');
            $t->string('model');
            $t->text('reasoning_config')->nullable();
            $t->integer('response_level')->nullable();
            $t->boolean('enabled')->default(true);
            $t->boolean('is_default')->default(false);
            $t->boolean('extended_context')->default(false);
            $t->timestamps();
        });
        Schema::create('conversations', function (Blueprint $t) {
            $t->id();
            $t->string('uuid', 36);
            $t->uuid('workspace_id')->nullable();
            $t->uuid('agent_id')->nullable();
            $t->string('provider_type');
            $t->string('model');
            $t->string('title')->nullable();
            $t->string('working_directory')->nullable();
            $t->string('status')->default('idle');
            $t->text('reasoning_config')->nullable();
            $t->integer('response_level')->nullable();
            $t->string('provider_session_id')->nullable();
            $t->unsignedInteger('context_window_size')->nullable();
            $t->timestamp('last_activity_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('conversation_id');
            $t->string('role');
            $t->text('content');
            $t->integer('sequence');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('subagent_tasks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('parent_conversation_uuid', 36)->nullable();
            $t->string('child_conversation_uuid', 36);
            $t->uuid('agent_id');
            $t->text('prompt');
            $t->boolean('is_background')->default(false);
            $t->timestamp('result_delivered_at')->nullable();
            $t->timestamp('parent_notified_at')->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->unsignedInteger('start_sequence')->nullable();
            $t->timestamps();
        });

        Queue::fake();

        $stream = Mockery::mock(StreamManager::class);
        $stream->shouldReceive('isStreaming')->andReturnUsing(fn ($uuid) => in_array($uuid, $this->streaming, true));
        $stream->shouldReceive('startStream')->andReturnNull();
        $this->app->instance(StreamManager::class, $stream);
    }

    private function agent(string $slug, string $provider = 'claude_code', string $model = 'claude-opus-5-5'): Agent
    {
        return Agent::create([
            'name' => $slug,
            'slug' => $slug,
            'provider' => $provider,
            'model' => $model,
            'enabled' => true,
        ]);
    }

    /**
     * A finished child conversation with one earlier task from the parent.
     *
     * @return array{Conversation, SubAgentTask}
     */
    private function finishedChild(Agent $agent, ?string $sessionId = 'sess-1', string $parent = self::PARENT): array
    {
        $conversation = Conversation::create([
            'agent_id' => $agent->id,
            'provider_type' => $agent->provider,
            'model' => $agent->model,
            'status' => Conversation::STATUS_IDLE,
            'provider_session_id' => $sessionId,
        ]);
        Message::create(['conversation_id' => $conversation->id, 'role' => 'user', 'content' => 'Write a poem', 'sequence' => 1]);
        Message::create(['conversation_id' => $conversation->id, 'role' => 'assistant', 'content' => 'Roses are red', 'sequence' => 2]);

        $task = SubAgentTask::create([
            'parent_conversation_uuid' => $parent,
            'child_conversation_uuid' => $conversation->uuid,
            'agent_id' => $agent->id,
            'prompt' => 'Write a poem',
            'is_background' => true,
        ]);

        return [$conversation, $task];
    }

    private function run_(array $input, ?string $parent = self::PARENT): \App\Tools\ToolResult
    {
        return (new SubAgentTool())->execute($input, new ExecutionContext('/tmp', conversationUuid: $parent));
    }

    public function test_resume_by_task_id_uses_same_agent_and_new_task(): void
    {
        $agent = $this->agent('opus');
        [$conversation, $task] = $this->finishedChild($agent);

        $result = $this->run_(['task_id' => $task->id, 'prompt' => 'Make it longer', 'background' => true]);

        $this->assertFalse($result->isError(), $result->output);
        $data = json_decode($result->output, true);
        $this->assertTrue($data['resumed']);
        $this->assertSame($task->id, $data['previous_task_id']);
        $this->assertSame($conversation->uuid, $data['conversation_uuid']);
        $this->assertNotSame($task->id, $data['task_id']);
        $this->assertSame('opus', $data['agent']);
        $this->assertStringContainsString("--conversation-id={$conversation->uuid}", $data['resume_command']);

        $newTask = SubAgentTask::find($data['task_id']);
        $this->assertSame(2, $newTask->start_sequence);
        $this->assertSame(Conversation::STATUS_PROCESSING, $conversation->fresh()->status);

        // Session exists: the prompt goes as-is (the CLI resumes its own session)
        Queue::assertPushed(ProcessConversationStream::class, function ($job) use ($conversation) {
            $props = (array) $job;
            return in_array($conversation->uuid, $props, true) && in_array('Make it longer', $props, true);
        });
    }

    public function test_resumed_task_output_only_contains_new_messages(): void
    {
        $agent = $this->agent('opus');
        [$conversation, $task] = $this->finishedChild($agent);

        $data = json_decode($this->run_(['conversation_id' => $conversation->uuid, 'prompt' => 'More', 'background' => true])->output, true);
        Message::create(['conversation_id' => $conversation->id, 'role' => 'user', 'content' => 'More', 'sequence' => 3]);
        Message::create(['conversation_id' => $conversation->id, 'role' => 'assistant', 'content' => 'Violets are blue', 'sequence' => 4]);

        $this->assertSame('Violets are blue', SubAgentTask::find($data['task_id'])->collectOutput());
        $this->assertSame("Roses are red\n\nViolets are blue", $task->fresh()->collectOutput());
    }

    public function test_resume_by_other_parent_is_refused(): void
    {
        [$conversation] = $this->finishedChild($this->agent('opus'));

        $result = $this->run_(['conversation_id' => $conversation->uuid, 'prompt' => 'x'], '22222222-2222-4222-8222-222222222222');

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('was not spawned by this conversation', $result->output);
    }

    public function test_resume_without_parent_context_is_refused(): void
    {
        [$conversation] = $this->finishedChild($this->agent('opus'));

        $result = $this->run_(['conversation_id' => $conversation->uuid, 'prompt' => 'x'], null);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('POCKETDEV_CONVERSATION_UUID', $result->output);
    }

    public function test_running_conversation_points_to_subagent_message(): void
    {
        [$conversation, $task] = $this->finishedChild($this->agent('opus'));
        $this->streaming[] = $conversation->uuid;

        $result = $this->run_(['task_id' => $task->id, 'prompt' => 'x']);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString("pd subagent:message --task-id={$task->id}", $result->output);
    }

    public function test_other_provider_agent_is_refused(): void
    {
        [$conversation] = $this->finishedChild($this->agent('opus'));
        $this->agent('glm', 'opencode', 'glm-5.3');

        $result = $this->run_(['conversation_id' => $conversation->uuid, 'agent' => 'glm', 'prompt' => 'x']);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString("provider 'opencode'", $result->output);
        $this->assertSame('claude-opus-5-5', $conversation->fresh()->model);
    }

    public function test_same_provider_agent_switch_applies_its_model(): void
    {
        [$conversation] = $this->finishedChild($this->agent('opus'));
        $sonnet = $this->agent('sonnet', 'claude_code', 'claude-sonnet-5-5');

        $result = $this->run_(['conversation_id' => $conversation->uuid, 'agent' => 'sonnet', 'prompt' => 'x', 'background' => true]);

        $this->assertFalse($result->isError(), $result->output);
        $fresh = $conversation->fresh();
        $this->assertSame($sonnet->id, $fresh->agent_id);
        $this->assertSame('claude-sonnet-5-5', $fresh->model);
        $this->assertSame('sess-1', $fresh->provider_session_id);
    }

    public function test_cli_conversation_without_session_sends_history_along(): void
    {
        [$conversation, $task] = $this->finishedChild($this->agent('opus'), null);

        $result = $this->run_(['task_id' => $task->id, 'prompt' => 'Make it longer', 'background' => true]);

        $this->assertFalse($result->isError(), $result->output);
        $this->assertNotEmpty(json_decode($result->output, true)['notes'] ?? []);

        Queue::assertPushed(ProcessConversationStream::class, function ($job) {
            foreach ((array) $job as $value) {
                if (is_string($value) && str_contains($value, '<previous-conversation>')
                    && str_contains($value, 'Roses are red') && str_ends_with($value, 'Make it longer')) {
                    return true;
                }
            }
            return false;
        });

        // The task keeps the user's own prompt, not the history block
        $newTask = SubAgentTask::where('child_conversation_uuid', $conversation->uuid)->whereKeyNot($task->id)->first();
        $this->assertSame('Make it longer', $newTask->prompt);
    }

    public function test_task_id_and_other_conversation_id_conflict(): void
    {
        [, $task] = $this->finishedChild($this->agent('opus'));

        $result = $this->run_(['task_id' => $task->id, 'conversation_id' => (string) Str::uuid(), 'prompt' => 'x']);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('Pass only one of them', $result->output);
    }

    public function test_agent_still_required_for_a_new_run(): void
    {
        $result = $this->run_(['prompt' => 'x']);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('agent is required', $result->output);
    }

    public function test_earlier_tasks_of_a_resumed_conversation_are_not_running(): void
    {
        [$conversation, $task] = $this->finishedChild($this->agent('opus'));
        $this->assertSame('completed', $task->getStatus());

        $data = json_decode($this->run_(['task_id' => $task->id, 'prompt' => 'More', 'background' => true])->output, true);
        $newTask = SubAgentTask::find($data['task_id']);

        // One conversation is processing: only its newest task counts as running
        $this->assertSame(Conversation::STATUS_PROCESSING, $conversation->fresh()->status);
        $this->assertSame('running', $newTask->getStatus());
        $this->assertSame('completed', $task->fresh()->getStatus());
        $this->assertNotNull($task->fresh()->supersededAt());
        $this->assertNull($newTask->supersededAt());
        $this->assertSame([$newTask->id], SubAgentTask::latestPerConversation()->pluck('id')->all());
    }
}

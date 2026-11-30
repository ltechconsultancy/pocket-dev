<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubAgentTask extends Model
{
    use HasUuids;

    protected $table = 'subagent_tasks';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'parent_conversation_uuid',
        'child_conversation_uuid',
        'agent_id',
        'prompt',
        'is_background',
        'result_delivered_at',
        'parent_notified_at',
        'cancelled_at',
        'start_sequence',
    ];

    protected $casts = [
        'is_background' => 'boolean',
        'result_delivered_at' => 'datetime',
        'parent_notified_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'start_sequence' => 'integer',
    ];

    /** Per-instance cache for supersededAt(). */
    private bool $supersededChecked = false;
    private mixed $supersededValue = null;

    /** Cached result of the start_sequence column check (null = not checked yet). */
    private static ?bool $hasStartSequenceColumn = null;

    /**
     * Whether the start_sequence column exists. Lets the code run before the
     * migration has been applied (resumed tasks then report all output).
     */
    public static function supportsStartSequence(): bool
    {
        if (static::$hasStartSequenceColumn === null) {
            try {
                static::$hasStartSequenceColumn = \Illuminate\Support\Facades\Schema::hasColumn('subagent_tasks', 'start_sequence');
            } catch (\Throwable) {
                static::$hasStartSequenceColumn = false;
            }
        }

        return static::$hasStartSequenceColumn;
    }

    // -------------------------------------------------------------------------
    // Relationships
    // -------------------------------------------------------------------------

    public function childConversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'child_conversation_uuid', 'uuid');
    }

    public function parentConversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'parent_conversation_uuid', 'uuid');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    // -------------------------------------------------------------------------
    // Derived methods (read from the child conversation live, no caching)
    // -------------------------------------------------------------------------

    /**
     * Atomically claim the right to hand this task's result to the parent.
     *
     * Exactly one of "foreground waiter returned it" or "notification pushed to the
     * parent" wins, so the parent never gets the same result twice and never zero times.
     *
     * @param 'result_delivered_at'|'parent_notified_at' $column
     */
    public function claimDelivery(string $column): bool
    {
        $claimed = static::query()
            ->whereKey($this->id)
            ->whereNull('result_delivered_at')
            ->whereNull('parent_notified_at')
            ->whereNull('cancelled_at')
            ->update([$column => now()]);

        return $claimed === 1;
    }

    /**
     * Get the current status of the subagent task.
     * Derived from the child conversation's status.
     */
    public function getStatus(): string
    {
        $conversation = $this->childConversation;
        if (!$conversation) {
            return 'pending';
        }

        // A resumed conversation gets a new task per turn. The earlier tasks of that
        // conversation are finished, even while the conversation is processing the
        // newer turn (otherwise the UI shows one running sub-agent N times).
        if ($this->supersededAt() !== null) {
            return 'completed';
        }
        return match ($conversation->status) {
            Conversation::STATUS_IDLE, Conversation::STATUS_ARCHIVED => 'completed',
            Conversation::STATUS_PROCESSING => 'running',
            Conversation::STATUS_FAILED => 'failed',
            default => 'pending',
        };
    }

    /**
     * When a newer task resumed the same child conversation (= when this task's turn
     * ended at the latest), or null when this is the newest task of its conversation.
     */
    public function supersededAt(): ?\Carbon\Carbon
    {
        if (!$this->supersededChecked) {
            $next = static::query()
                ->where('child_conversation_uuid', $this->child_conversation_uuid)
                ->whereKeyNot($this->getKey())
                ->where(fn ($q) => $q->where('created_at', '>', $this->created_at)
                    ->orWhere(fn ($q) => $q->where('created_at', $this->created_at)->where('id', '>', $this->getKey())))
                ->orderBy('created_at')
                ->value('created_at');
            $this->supersededValue = $next;
            $this->supersededChecked = true;
        }

        $value = $this->supersededValue;

        return $value === null ? null : \Illuminate\Support\Carbon::parse($value);
    }

    /**
     * Scope: only the newest task of each child conversation (the one whose
     * status follows the conversation).
     */
    public function scopeLatestPerConversation($query)
    {
        return $query->whereNotExists(function ($q) {
            $q->selectRaw('1')
                ->from('subagent_tasks as newer')
                ->whereColumn('newer.child_conversation_uuid', 'subagent_tasks.child_conversation_uuid')
                ->where(fn ($q) => $q->whereColumn('newer.created_at', '>', 'subagent_tasks.created_at')
                    ->orWhere(fn ($q) => $q->whereColumn('newer.created_at', 'subagent_tasks.created_at')
                        ->whereColumn('newer.id', '>', 'subagent_tasks.id')));
        });
    }

    /**
     * Collect the output of this task: the assistant messages in the child conversation.
     * For a resumed task only the messages written after the resume (start_sequence).
     */
    public function collectOutput(): string
    {
        $conversation = $this->childConversation;
        if (!$conversation) {
            return '';
        }

        $messages = $conversation->messages()
            ->where('role', 'assistant')
            ->when($this->start_sequence !== null, fn ($q) => $q->where('sequence', '>', $this->start_sequence))
            ->orderBy('sequence')
            ->get();

        $output = [];
        foreach ($messages as $message) {
            $text = trim($message->getTextContent());
            if ($text !== '') {
                $output[] = $text;
            }
        }

        return implode("\n\n", $output);
    }

    /**
     * Get error message if the task failed.
     */
    public function getError(): ?string
    {
        $conversation = $this->childConversation;
        if (!$conversation || $conversation->status !== Conversation::STATUS_FAILED) {
            return null;
        }

        $errorMessage = $conversation->messages()
            ->where('role', 'error')
            // reorder(): the messages() relation already sorts by sequence ASC, which
            // would otherwise win over the DESC below and return the FIRST message
            ->reorder()
            ->orderByDesc('sequence')
            ->first();

        if ($errorMessage) {
            $content = $errorMessage->content;
            if (is_array($content)) {
                foreach ($content as $block) {
                    if (is_array($block) && ($block['type'] ?? '') === 'text') {
                        return $block['text'];
                    }
                }
            }
            if (is_string($content)) {
                return $content;
            }
        }

        return 'Task failed (no error details available)';
    }
}

# Sub-agents

PocketDev agents can start other PocketDev agents ("sub-agents") as their own conversations, across providers (Claude Code, Codex, OpenCode, Cursor Agent, API providers).

## Commands

| Command | What it does |
|---------|--------------|
| `pd subagent:run --agent=<slug> --prompt="..." [--background]` | Start a new sub-agent conversation |
| `pd subagent:run --conversation-id=<uuid> --prompt="..." [--agent=<slug>] [--background]` | Resume a **finished** sub-agent conversation with its full context |
| `pd subagent:run --task-id=<task> --prompt="..." [--background]` | Same, by an earlier task id |
| `pd subagent:message --task-id=<task> --prompt="..." [--wait]` | Running task: queue a mid-stream message. Finished task: resume it (background unless `--wait`) |
| `pd subagent:output --task-id=<task>` | Peek at status/output of a task |
| `pd subagent:cancel --task-id=<task>` | Stop a running task |

The same is available as the `SubAgent` tool (`agent`, `prompt`, `background`, `conversation_id`, `task_id`) and as per-agent tools (`agent_<slug>`, with `conversation_id`).

## Tasks and conversations

- A **task** (`subagent_tasks` row) is one run: one prompt, one result, one notification.
- A **conversation** is the sub-agent's chat. A conversation can have several tasks: the first spawn plus every resume.
- `subagent_tasks.start_sequence` stores the highest message sequence when a resumed task started. A task's output is only the assistant messages after that point, so a resumed task reports its own answer and not the whole conversation again. NULL = everything (fresh spawns, older tasks).

Results always carry `task_id`, `conversation_uuid` (also as `conversation_id` for backwards compatibility) and a ready `resume_command`. The `<subagent-notification>` that a finished background task pushes into the parent shows the same.

## Resuming (`SubAgentRunner::resume`)

1. The caller must be a PocketDev conversation (`POCKETDEV_CONVERSATION_UUID`), and that conversation must have started the sub-agent (a `subagent_tasks` row with that parent and child). The child must be in the caller's workspace.
2. A child that is still processing/streaming is refused; use `subagent:message` for mid-stream messages.
3. `--agent` defaults to the conversation's agent. Another agent is allowed if it has the **same provider**: the conversation then takes its `agent_id`, model, response level and reasoning config (context window recalculated). A different provider is refused with a clear error, because each provider keeps its own session/format (same rule as the chat UI's agent switch).
4. A new task is created and `ProcessConversationStream` is dispatched on the existing conversation:
   - **Claude Code / Cursor Agent**: `--resume <provider_session_id>`
   - **OpenCode**: `-s <sessionID>`
   - **Codex**: its own session resume
   - **API providers** (Anthropic, OpenAI, compatible): the history is rebuilt from the database
5. CLI providers without a stored `provider_session_id` (for example the first run failed before the CLI reported a session) would start fresh. Then the earlier user/assistant messages (up to 40,000 characters, newest kept) are sent along in a `<previous-conversation>` block before the new prompt, and the result notes this.
6. Background: the parent's turn ends and the result arrives as a `<subagent-notification>`. Foreground: the command waits, like a new run.

`subagent:message` on a task that is no longer streaming (completed, failed or cancelled) runs the same resume via `SubAgentTool` with `task_id` and reports `"resumed": true` with the new task id.

## Files

| File | Role |
|------|------|
| `app/Services/SubAgentRunner.php` | spawn, resume, foreground wait |
| `app/Services/SubAgentResume.php` | pure helpers: resume command, provider-switch rule, history fallback prompt |
| `app/Tools/SubAgentTool.php` | tool + agent resolution (`task_id` → conversation, default agent) |
| `app/Console/Commands/SubAgentRunCommand.php` | `pd subagent:run` |
| `app/Console/Commands/SubAgentMessageCommand.php` | `pd subagent:message` (mid-stream or resume) |
| `app/Jobs/NotifyParentOfSubAgentCompletion.php` | pushes the result into the parent |
| `app/Models/SubAgentTask.php` | task status, output (`start_sequence`), delivery claim |
| `tests/Unit/SubAgentResumeTest.php` | unit tests for the helpers |

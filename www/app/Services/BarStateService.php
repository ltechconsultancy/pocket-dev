<?php

namespace App\Services;

use App\Models\AppTrayItem;
use App\Models\Conversation;
use App\Models\Session;
use App\Models\TodoTask;
use App\Models\Workspace;
use App\Panels\PanelRegistry;

/**
 * Everything the PocketDev Bar (/bar) shows, in one response, so the bar only
 * needs one light poll: sessions with their tabs and status, running sub-agents,
 * todo counts, Claude usage and the App Tray.
 *
 * Read-only: no writes, no new tables. Session icon/colour/label are derived
 * from the App Tray (an app whose title matches the session name), else from a
 * stable hash of the name.
 */
class BarStateService
{
    /** Palette for sessions without a matching app (stable per name). */
    private const COLORS = ['#7c3aed', '#b91c1c', '#15803d', '#0f766e', '#c2410c', '#1d4ed8', '#be185d', '#4d7c0f', '#334155', '#a16207'];

    public function __construct(
        private SubAgentMonitor $subagents,
        private PanelRegistry $panels,
        private ClaudeCodeUsageService $claudeUsage,
    ) {}

    public function activeWorkspace(?string $workspaceId = null): ?Workspace
    {
        if ($workspaceId) {
            return Workspace::find($workspaceId);
        }

        return Workspace::whereNotNull('last_accessed_at')->orderByDesc('last_accessed_at')->first()
            ?? Workspace::orderBy('created_at')->first();
    }

    public function state(?string $workspaceId = null, int $limit = 12): array
    {
        $workspace = $this->activeWorkspace($workspaceId);
        $apps = AppTrayItem::ordered()->get();
        $running = $this->runningCounts();
        $panelIcons = $this->panelIcons();

        $sessions = [];
        if ($workspace) {
            $rows = Session::forWorkspace($workspace->id)
                ->active()
                ->with(['screens' => fn($q) => $q->with(['conversation:id,uuid,title,status,last_activity_at', 'panel:id,slug,name'])])
                ->orderByDesc('updated_at')
                ->limit($limit)
                ->get();

            foreach ($rows as $session) {
                $sessions[] = $this->sessionArray($session, $apps, $running, $panelIcons);
            }
        }

        return [
            'workspace' => $workspace ? ['id' => $workspace->id, 'name' => $workspace->name] : null,
            'sessions' => $sessions,
            'todo' => $this->todo(),
            'usage' => $this->usage(),
            'apps' => $apps->map->toTrayArray()->values()->all(),
            'server_time' => now()->toIso8601String(),
        ];
    }

    private function sessionArray(Session $session, $apps, array $running, array $panelIcons): array
    {
        $screens = $session->screens->keyBy('id');
        $order = array_values(array_filter((array) ($session->screen_order ?? []), fn($id) => $screens->has($id)));
        foreach ($screens->keys() as $id) {
            if (!in_array($id, $order, true)) {
                $order[] = $id;
            }
        }

        $tabs = [];
        foreach ($order as $id) {
            $screen = $screens[$id];
            if ($screen->type === 'chat') {
                $conv = $screen->conversation;
                if (!$conv || $conv->status === Conversation::STATUS_ARCHIVED) {
                    continue;
                }
                $tabs[] = [
                    'id' => $screen->id,
                    'type' => 'chat',
                    'label' => $conv->title ?: ('Chat ' . ($screen->chat_number ?? '')),
                    'status' => $conv->status,
                    'conversation_uuid' => $conv->uuid,
                    'subagents' => (int) ($running['conversations'][$conv->uuid] ?? 0),
                    'activity_at' => $conv->last_activity_at?->toIso8601String(),
                ];
            } else {
                $slug = $screen->panel_slug ?: $screen->panel?->slug;
                $tabs[] = [
                    'id' => $screen->id,
                    'type' => 'panel',
                    'label' => $screen->panel?->name ?: ($panelIcons[$slug]['name'] ?? ($slug ?: 'Paneel')),
                    'icon' => $panelIcons[$slug]['icon'] ?? 'fa-solid fa-table-columns',
                    'status' => null,
                    'subagents' => 0,
                ];
            }
        }

        $statuses = array_column(array_filter($tabs, fn($t) => $t['type'] === 'chat'), 'status');
        $status = in_array(Conversation::STATUS_PROCESSING, $statuses, true) ? 'processing'
            : (in_array(Conversation::STATUS_FAILED, $statuses, true) ? 'failed' : 'idle');

        $name = $session->name ?: 'Nieuwe sessie';
        $app = $this->matchApp($name, $apps);

        return [
            'id' => $session->id,
            'name' => $name,
            'label' => $this->shortLabel($app?->title ?? $name),
            'icon' => $app ? AppTrayItem::normalizeIcon($app->icon) : 'fa-solid fa-comments',
            'icon_type' => $app?->icon_type ?? 'fa',
            'color' => self::COLORS[abs(crc32(mb_strtolower($app?->title ?? $name))) % count(self::COLORS)],
            'app' => $app ? ['title' => $app->title, 'url' => $app->url] : null,
            'status' => $status,
            'subagents' => (int) ($running['sessions'][$session->id] ?? 0),
            'last_active_screen_id' => $session->last_active_screen_id,
            'updated_at' => $session->updated_at?->toIso8601String(),
            'tabs' => $tabs,
        ];
    }

    /** App whose title appears in the session name (or the other way round). */
    private function matchApp(string $name, $apps): ?AppTrayItem
    {
        $n = mb_strtolower($name);
        $best = null;
        foreach ($apps as $app) {
            $t = mb_strtolower(trim($app->title));
            if ($t === '' || mb_strlen($t) < 3) {
                continue;
            }
            $first = explode(' ', $t)[0];
            if (str_contains($n, $t) || str_contains($t, $n) || (mb_strlen($first) >= 4 && str_contains($n, $first))) {
                if (!$best || mb_strlen($t) > mb_strlen(mb_strtolower($best->title))) {
                    $best = $app;
                }
            }
        }

        return $best;
    }

    private function shortLabel(string $text): string
    {
        $first = preg_split('/[\s\-_·]+/u', trim($text))[0] ?? $text;

        return mb_strlen($first) > 8 ? mb_substr($first, 0, 7) . '…' : $first;
    }

    private function runningCounts(): array
    {
        try {
            return $this->subagents->runningCounts();
        } catch (\Throwable) {
            return ['sessions' => [], 'conversations' => []];
        }
    }

    private function panelIcons(): array
    {
        try {
            $out = [];
            foreach ($this->panels->allAvailable() as $p) {
                if (!empty($p['slug'])) {
                    $out[$p['slug']] = ['icon' => $p['icon'] ?? null, 'name' => $p['name'] ?? $p['slug']];
                }
            }

            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    private function todo(): array
    {
        $today = TodoService::today()->format('Y-m-d');
        $open = TodoTask::whereNull('done_at');

        $next = (clone $open)->whereNull('parent_id')
            ->orderByRaw('deadline is null')->orderBy('deadline')->orderBy('sort_order')
            ->limit(5)->get(['id', 'title', 'deadline']);

        return [
            'open' => (clone $open)->count(),
            'overdue' => (clone $open)->whereNotNull('deadline')->whereDate('deadline', '<', $today)->count(),
            'today' => (clone $open)->whereNotNull('deadline')->whereDate('deadline', '<=', $today)->count(),
            'items' => $next->map(fn($t) => [
                'id' => $t->id,
                'title' => $t->title,
                'deadline' => $t->deadline?->format('Y-m-d'),
                'overdue' => $t->deadline && $t->deadline->format('Y-m-d') < $today,
            ])->values()->all(),
        ];
    }

    private function usage(): ?array
    {
        try {
            $u = $this->claudeUsage->getUtilization();
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($u)) {
            return null;
        }
        $win = fn($w) => is_array($w) && isset($w['utilization'])
            ? ['percent' => (float) $w['utilization'], 'resets_at' => $w['resets_at'] ?? null] : null;

        return ['five_hour' => $win($u['five_hour'] ?? null), 'seven_day' => $win($u['seven_day'] ?? null)];
    }
}

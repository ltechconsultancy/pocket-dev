<!DOCTYPE html>
{{-- PocketDev Bar: the always-on-top desktop sidebar.
     Loaded by the thin Windows shell (bar-shell/), works in a normal browser too.
     All UI + logic here; the shell only offers a fixed set of native calls (public/js/bar-bridge.js).
     Data: one poll of GET /api/bar/state (App\Services\BarStateService). --}}
<html lang="nl" class="pd-bar">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>PocketDev Bar</title>
    <link rel="icon" href="/favicon.ico?v=3" sizes="any">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
    <link rel="stylesheet" href="/themes/subagents.css?v=2">
    <link rel="stylesheet" href="/themes/brutalism.css?v=12">
    <link rel="stylesheet" href="/themes/glass.css?v=1">
    <script>
        // Theme before first paint. Bar theme is per device ("pd-bar-theme"); "follow" = same as PocketDev ("pd-theme").
        (function () {
            var t = 'follow', a = null;
            try { t = localStorage.getItem('pd-bar-theme') || 'follow'; a = localStorage.getItem('pd-bar-alpha'); } catch (e) {}
            if (t === 'follow') { try { t = localStorage.getItem('pd-theme') || 'classic'; } catch (e) { t = 'classic'; } }
            var el = document.documentElement;
            if (t === 'brutal-light' || t === 'brutal-dark') el.setAttribute('data-theme', t);
            else if (t.indexOf('glass') === 0) {
                el.setAttribute('data-theme', 'glass');
                var v = t.split('-')[1]; if (v) el.setAttribute('data-glass', v);
                if (a) { el.style.setProperty('--g-a', a); el.style.setProperty('--g-a2', Math.min(1, +a + .06)); el.style.setProperty('--g-an', a); }
            }
        })();
    </script>
    @vite(['resources/css/app.css'])
    <style>
        html, body { margin: 0; height: 100%; overflow: hidden; background: transparent !important; }
        body { font-family: var(--font-sans, 'Instrument Sans', system-ui, sans-serif); }
        [x-cloak] { display: none !important; }
        .bar-scroll { scrollbar-width: none; } .bar-scroll::-webkit-scrollbar { display: none; }
        .ses { border-radius: 8px; }
        html[data-theme^="brutal"] .ses { border-radius: 0; border: 2px solid var(--b-line); }
        html[data-theme^="brutal"] .group .ses { box-shadow: 2px 2px 0 var(--b-ink); }
        .note { background: color-mix(in srgb, var(--color-gray-800) 82%, transparent); backdrop-filter: blur(8px); border: 1px solid var(--color-gray-700); border-radius: 8px; }
        html[data-theme^="brutal"] .note { border: 2px solid var(--b-line); border-radius: 0; box-shadow: 3px 3px 0 var(--b-shadow) !important; }
        .sa-status.sa-xs { width: 22px; height: 22px; border-radius: 6px; font-size: 10px; }
        html[data-theme^="brutal"] .sa-status.sa-xs { border-radius: 0; border-width: 2px; }
        .sa-status-ask { background: #78350f; color: #fcd34d; }
        html[data-theme^="brutal"] .sa-status-ask { background: var(--b-yellow); color: #0a0a0a; }
        .spin { animation: barspin 1s linear infinite; } @keyframes barspin { to { transform: rotate(360deg) } }
        .bar-frame { border: 0; width: 100%; height: 100%; background: transparent; }
    </style>
</head>
<body class="text-gray-100 antialiased" x-data="pdBarApp()" x-init="init()">

{{-- ============================================================ shell --}}
<div class="fixed top-0 bottom-0 flex gap-2 p-1" :class="edge === 'right' ? 'right-0 flex-row-reverse' : 'left-0'">

    {{-- ---------- rail (collapsed, ~1.5 cm) ---------- --}}
    <nav x-show="!expanded" data-bar-hit data-glass-panel
         class="bar-rail w-14 h-full bg-gray-800 border border-gray-700 rounded-xl flex flex-col items-center py-2 gap-1.5 shadow-lg shrink-0">
        <button class="g-logo w-8 h-8 rounded-lg bg-gray-900 border border-gray-700 grid place-items-center text-[11px] font-bold cursor-pointer"
                @click="expanded = true" title="Uitklappen">PD</button>
        <button class="g-new w-8 h-8 rounded-lg bg-emerald-600/90 text-white grid place-items-center text-sm cursor-pointer"
                @click="newSession()" title="Nieuwe sessie"><i class="fa-solid fa-plus"></i></button>
        <div class="w-6 border-t border-gray-700 my-1"></div>

        <div class="bar-scroll flex-1 min-h-0 overflow-y-auto flex flex-col items-center gap-1.5 w-full">
            <template x-for="s in sessions" :key="s.id">
                <button class="relative w-[50px] flex flex-col items-center gap-1 py-1 cursor-pointer rounded-lg hover:bg-gray-700"
                        :class="panel?.type === 'tabs' && panel.sessionId === s.id || chat?.sessionId === s.id ? 'group bg-gray-700' : ''"
                        :title="s.name" @click="toggleTabs(s.id, $event)">
                    <span class="ses w-8 h-8 grid place-items-center text-white text-[13px]" :style="`background:${s.color}`">
                        <template x-if="s.icon_type === 'emoji'"><span x-text="s.icon"></span></template>
                        <template x-if="s.icon_type !== 'emoji'"><i :class="s.icon"></i></template>
                    </span>
                    <span class="text-[9px] leading-none text-gray-300 font-semibold max-w-[48px] truncate" x-text="s.label"></span>
                    <span class="absolute top-0 right-0.5" x-html="statusSq(s.status, 'w-3 h-3', 'text-[7px]')"></span>
                    <span x-show="s.subagents > 0" class="absolute top-0 left-0 sa-badge rounded-full !px-1 !text-[8px] leading-tight" x-text="s.subagents"></span>
                </button>
            </template>
        </div>

        <div class="w-6 border-t border-gray-700 my-1"></div>
        <button class="w-8 h-8 rounded-lg text-gray-400 grid place-items-center hover:bg-gray-700 cursor-pointer" @click="openPanel('apps')" title="Apps"><i class="fa-solid fa-table-cells"></i></button>
        <button class="relative w-8 h-8 rounded-lg text-gray-400 grid place-items-center hover:bg-gray-700 cursor-pointer" @click="openPanel('todo')" title="Todo">
            <i class="fa-solid fa-list-check"></i>
            <span x-show="todoBadge() > 0" class="absolute -top-0.5 -right-1 bg-red-600 text-white text-[8px] font-bold rounded-full px-1" x-text="todoBadge()"></span>
        </button>
        <button class="w-8 h-8 rounded-full grid place-items-center cursor-pointer" @click="openPanel('settings')" :title="usageTitle()">
            <span class="w-7 h-7 rounded-full grid place-items-center text-[8px] font-bold text-white"
                  :style="`background: conic-gradient(${usageColor()} 0 ${usagePct()}%, rgba(127,127,127,.35) ${usagePct()}% 100%)`">
                <span class="w-[21px] h-[21px] rounded-full bg-gray-800 grid place-items-center" x-text="usage?.five_hour ? Math.round(usage.five_hour.percent) : '·'"></span>
            </span>
        </button>
        <button class="w-8 h-8 rounded-lg text-gray-400 grid place-items-center hover:bg-gray-700 cursor-pointer" @click="openPanel('settings')" title="Instellingen"><i class="fa-solid fa-gear"></i></button>
    </nav>

    {{-- ---------- expanded sidebar (same list as PocketDev's sidebar) ---------- --}}
    <div x-show="expanded" x-cloak data-bar-hit data-glass-panel
         class="w-72 h-full bg-gray-800 border border-gray-700 rounded-xl flex flex-col shadow-lg overflow-hidden shrink-0">
        <div class="p-3 border-b border-gray-700">
            <div class="flex items-center mb-3 gap-2">
                <h2 class="text-base font-semibold flex-1">PocketDev</h2>
                <span class="text-[11px] text-gray-500 truncate max-w-[110px]" x-text="workspace?.name || ''"></span>
                <button class="text-gray-400 hover:text-white cursor-pointer" @click="openExternal('/')" title="Open PocketDev"><i class="fa-solid fa-arrow-up-right-from-square text-xs"></i></button>
                <button class="text-gray-400 hover:text-white cursor-pointer" @click="expanded = false" title="Inklappen"><i class="fa-solid" :class="edge === 'right' ? 'fa-chevron-right' : 'fa-chevron-left'"></i></button>
            </div>
            <div class="flex items-center gap-2">
                <button class="flex-1 py-2 rounded-lg text-sm bg-emerald-600/90 text-white cursor-pointer" @click="newSession()" title="Nieuwe sessie"><i class="fa-solid fa-plus"></i></button>
                <button class="flex-1 py-2 rounded-lg text-sm bg-blue-600/90 text-white cursor-pointer" @click="openPanel('settings')" title="Uiterlijk"><i class="fa-solid fa-palette"></i></button>
            </div>
        </div>
        <div class="flex-1 overflow-y-auto p-2 bar-scroll">
            <template x-for="s in sessions" :key="s.id">
                <div class="relative px-2 py-1.5 mb-0.5 rounded hover:bg-gray-700 cursor-pointer" :class="openSession === s.id ? 'group bg-gray-700' : ''">
                    <div class="flex items-center gap-1.5" @click="openSession = openSession === s.id ? null : s.id">
                        <span class="ses w-5 h-5 grid place-items-center text-white text-[10px] shrink-0" :style="`background:${s.color}`"><i :class="s.icon_type === 'emoji' ? '' : s.icon" x-text="s.icon_type === 'emoji' ? s.icon : ''"></i></span>
                        <span class="text-xs text-gray-300 truncate flex-1" x-text="s.name"></span>
                        <span x-html="statusSq(s.status)"></span>
                        <span x-show="s.subagents > 0" class="sa-badge inline-flex items-center gap-1 rounded-full shrink-0"><i class="fa-solid fa-robot animate-pulse"></i><span x-text="s.subagents"></span></span>
                        <span class="text-[10px] text-gray-500" x-text="s.tabs.length + ' tab' + (s.tabs.length === 1 ? '' : 's')"></span>
                        <i class="fa-solid text-[9px] text-gray-500 w-3 text-center" :class="openSession === s.id ? 'fa-chevron-down' : 'fa-chevron-right'"></i>
                    </div>
                    <div x-show="openSession !== s.id" class="text-xs text-gray-500 mt-0.5 ml-[26px]" x-text="ago(s.updated_at)"></div>
                    <div x-show="openSession === s.id" class="mt-1.5 ml-1 pl-3 border-l border-gray-600 space-y-0.5">
                        <template x-for="t in s.tabs" :key="t.id">
                            <div class="flex items-center gap-1.5 px-1.5 py-1 rounded text-xs text-gray-300 hover:bg-gray-800" @click.stop="openChat(s, t)">
                                <span x-html="tabSq(t)"></span><span class="truncate flex-1" x-text="t.label"></span>
                                <span x-show="t.subagents > 0" class="sa-badge inline-flex items-center gap-1 rounded-full"><i class="fa-solid fa-robot animate-pulse"></i><span x-text="t.subagents"></span></span>
                            </div>
                        </template>
                        <div class="flex items-center gap-1.5 px-1.5 py-1 text-xs text-gray-400" @click.stop="newTab(s)"><span class="w-4 text-center"><i class="fa-solid fa-plus text-[9px]"></i></span>Nieuw tabblad</div>
                    </div>
                </div>
            </template>
            <div x-show="loaded && sessions.length === 0" class="text-center text-gray-500 text-xs mt-4">Nog geen sessies</div>
        </div>
        <div class="p-3 border-t border-gray-700 text-xs text-gray-400 space-y-1.5">
            <template x-if="usage?.five_hour">
                <div class="flex items-center gap-2">5 uur <div class="flex-1 h-1.5 bg-gray-700 rounded overflow-hidden"><div class="h-full bg-amber-500" :style="`width:${usage.five_hour.percent}%`"></div></div><span class="text-gray-300" x-text="Math.round(usage.five_hour.percent) + '%'"></span></div>
            </template>
            <template x-if="usage?.seven_day">
                <div class="flex items-center gap-2">Week <div class="flex-1 h-1.5 bg-gray-700 rounded overflow-hidden"><div class="h-full bg-blue-500" :style="`width:${usage.seven_day.percent}%`"></div></div><span class="text-gray-300" x-text="Math.round(usage.seven_day.percent) + '%'"></span></div>
            </template>
            <div class="flex gap-3 pt-1">
                <button class="text-blue-400 cursor-pointer" @click="openPanel('apps')"><i class="fa-solid fa-table-cells mr-1"></i>Apps</button>
                <button class="text-blue-400 cursor-pointer" @click="openPanel('todo')"><i class="fa-solid fa-list-check mr-1"></i>Todo <span class="text-red-400" x-show="todoBadge() > 0" x-text="todoBadge()"></span></button>
                <button class="text-blue-400 ml-auto cursor-pointer" @click="openPanel('settings')"><i class="fa-solid fa-gear"></i></button>
            </div>
        </div>
    </div>

    {{-- ---------- panel: tabs of a session ---------- --}}
    <template x-if="panel?.type === 'tabs' && panelSession()">
        <div data-bar-hit data-glass-panel class="w-64 self-start bg-gray-800 border border-gray-700 rounded-xl shadow-lg shrink-0" :style="`margin-top:${panel.top}px`">
            <div class="px-3 py-2.5 border-b border-gray-700 flex items-center gap-2">
                <span class="ses w-6 h-6 grid place-items-center text-white text-[11px]" :style="`background:${panelSession().color}`"><i :class="panelSession().icon"></i></span>
                <span x-html="statusSq(panelSession().status)"></span>
                <span class="text-sm font-semibold truncate flex-1" x-text="panelSession().name"></span>
                <span class="text-[10px] text-gray-500" x-text="panelSession().tabs.length + ' tabs'"></span>
            </div>
            <div class="p-1.5 space-y-0.5 max-h-[60vh] overflow-y-auto bar-scroll">
                <template x-for="t in panelSession().tabs" :key="t.id">
                    <div data-screen-tab class="flex">
                        <button class="w-full flex items-center gap-2 px-2 py-1.5 rounded text-xs cursor-pointer"
                                :class="panelSession().last_active_screen_id === t.id ? 'border bg-gray-700 text-white border-gray-600' : 'text-gray-300 hover:bg-gray-700/50'"
                                @click="openChat(panelSession(), t)">
                            <span x-html="tabSq(t)"></span><span class="truncate flex-1 text-left" x-text="t.label"></span>
                            <span x-show="t.subagents > 0" class="sa-badge inline-flex items-center gap-1 rounded-full"><i class="fa-solid fa-robot animate-pulse"></i><span x-text="t.subagents"></span></span>
                        </button>
                    </div>
                </template>
                <button class="w-full flex items-center gap-2 px-2 py-1.5 rounded text-xs text-gray-400 hover:bg-gray-700/50 cursor-pointer" @click="newTab(panelSession())"><span class="w-4 text-center"><i class="fa-solid fa-plus text-[10px]"></i></span>Nieuw tabblad</button>
            </div>
            <div class="px-3 py-2 border-t border-gray-700 flex justify-between text-[11px]">
                <button class="text-blue-400 cursor-pointer" @click="openExternal('/session/' + panelSession().id)"><i class="fa-solid fa-arrow-up-right-from-square mr-1"></i>Open in PocketDev</button>
                <span class="text-gray-500" x-text="ago(panelSession().updated_at)"></span>
            </div>
        </div>
    </template>

    {{-- ---------- panel: chat (PocketDev's own session page, mobile layout) ---------- --}}
    <template x-if="chat">
        <section data-bar-hit data-glass-panel class="w-[460px] h-full bg-gray-900 border border-gray-700 rounded-xl flex flex-col shadow-lg overflow-hidden shrink-0">
            <div class="flex items-center gap-2 px-3 py-2 bg-gray-800 border-b border-gray-700">
                <span class="ses w-5 h-5 grid place-items-center text-white text-[10px]" :style="`background:${chat.color}`"><i :class="chat.icon"></i></span>
                <span class="text-sm font-semibold flex-1 truncate" x-text="chat.title"></span>
                <button class="text-gray-400 hover:text-white cursor-pointer" @click="openExternal('/session/' + chat.sessionId)" title="Open in PocketDev"><i class="fa-solid fa-up-right-and-down-left-from-center text-xs"></i></button>
                <button class="text-gray-400 hover:text-white cursor-pointer ml-2" @click="closeChat()" title="Sluiten"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <iframe class="bar-frame flex-1" :src="chat.src" x-ref="frame" allow="microphone; clipboard-read; clipboard-write"></iframe>
        </section>
    </template>

    {{-- ---------- panel: apps (App Tray) ---------- --}}
    <template x-if="panel?.type === 'apps'">
        <section data-bar-hit data-glass-panel class="w-72 self-end mb-16 bg-gray-800 border border-gray-700 rounded-xl shadow-lg p-3 shrink-0">
            <div class="flex items-center gap-2 mb-2"><i class="fa-solid fa-table-cells text-gray-400"></i><b class="text-sm flex-1">Apps</b>
                <button class="text-gray-400 cursor-pointer" @click="panel = null"><i class="fa-solid fa-xmark"></i></button></div>
            <div class="grid grid-cols-4 gap-1">
                <template x-for="a in apps" :key="a.id">
                    <button class="flex flex-col items-center gap-1 py-1.5 rounded-lg text-[10px] text-gray-300 hover:bg-gray-700 cursor-pointer"
                            :class="openApp === a.id ? 'group bg-gray-700' : ''" @click="a.links?.length ? (openApp = openApp === a.id ? null : a.id) : openExternal(a.url)">
                        <span class="w-8 h-8 rounded-lg bg-gray-700 grid place-items-center text-sm">
                            <template x-if="a.icon_type === 'emoji'"><span x-text="a.icon"></span></template>
                            <template x-if="a.icon_type === 'url'"><img :src="a.icon" class="w-5 h-5"></template>
                            <template x-if="a.icon_type !== 'emoji' && a.icon_type !== 'url'"><i :class="a.icon"></i></template>
                        </span>
                        <span class="truncate max-w-[60px]" x-text="a.title"></span>
                    </button>
                </template>
            </div>
            <template x-for="a in apps.filter(x => x.id === openApp)" :key="a.id">
                <div class="mt-2 border-t border-gray-700 pt-2 space-y-0.5">
                    <button class="w-full flex items-center gap-2 px-2 py-1.5 rounded text-xs hover:bg-gray-700 cursor-pointer" @click="openExternal(a.url)"><i class="fa-solid fa-arrow-up-right-from-square w-4 text-center"></i><span x-text="'Open ' + a.title"></span></button>
                    <template x-for="l in a.links"><button class="w-full flex items-center gap-2 px-2 py-1.5 rounded text-xs text-gray-300 hover:bg-gray-700 cursor-pointer" @click="openExternal(l.url)"><i :class="l.icon" class="w-4 text-center"></i><span x-text="l.title"></span></button></template>
                </div>
            </template>
        </section>
    </template>

    {{-- ---------- panel: todo ---------- --}}
    <template x-if="panel?.type === 'todo'">
        <section data-bar-hit data-glass-panel class="w-72 self-end mb-16 bg-gray-800 border border-gray-700 rounded-xl shadow-lg p-3 shrink-0 text-xs">
            <div class="flex items-center gap-2 mb-2"><i class="fa-solid fa-list-check text-gray-400"></i><b class="text-sm flex-1">Todo</b>
                <span class="text-gray-500" x-text="todo.open + ' open' + (todo.overdue ? ' · ' + todo.overdue + ' te laat' : '')"></span>
                <button class="text-gray-400 cursor-pointer ml-1" @click="panel = null"><i class="fa-solid fa-xmark"></i></button></div>
            <template x-for="t in todo.items" :key="t.id">
                <div class="flex items-start gap-2 px-1 py-1.5 rounded hover:bg-gray-700">
                    <button class="w-4 h-4 mt-0.5 rounded border border-gray-500 shrink-0 cursor-pointer grid place-items-center" @click="doneTodo(t)" title="Afvinken"><i x-show="t._done" class="fa-solid fa-check text-[9px]"></i></button>
                    <div class="min-w-0"><div class="text-gray-200 leading-snug" :class="t._done ? 'line-through opacity-60' : ''" x-text="t.title"></div>
                        <div x-show="t.deadline" class="text-[10px]" :class="t.overdue ? 'text-red-400' : 'text-gray-500'" x-text="(t.overdue ? 'te laat · ' : '') + t.deadline"></div></div>
                </div>
            </template>
            <div x-show="!todo.items.length" class="text-gray-500 py-2">Niets open.</div>
            <button class="text-blue-400 mt-2 cursor-pointer" @click="openExternal('/')">Alles in PocketDev</button>
        </section>
    </template>

    {{-- ---------- panel: settings (appearance + bar) ---------- --}}
    <template x-if="panel?.type === 'settings'">
        <section data-bar-hit data-glass-panel class="w-[300px] self-end mb-1 bg-gray-800 border border-gray-700 rounded-xl shadow-lg p-3 text-xs shrink-0">
            <div class="flex items-center gap-2 mb-3"><i class="fa-solid fa-palette text-gray-400"></i><b class="text-sm flex-1">Uiterlijk</b>
                <button class="text-gray-400 cursor-pointer" @click="panel = null"><i class="fa-solid fa-xmark"></i></button></div>
            <div class="grid grid-cols-2 gap-1.5">
                <template x-for="th in themes" :key="th.id">
                    <button class="flex items-center gap-2 px-2 py-1.5 rounded-lg border cursor-pointer text-left"
                            :class="theme === th.id ? 'group bg-gray-700 border-gray-600' : 'border-transparent hover:bg-gray-700'" @click="setTheme(th.id)">
                        <span class="flex shrink-0"><template x-for="(c, i) in th.sw"><span class="w-3.5 h-3.5 rounded-full" :style="`background:${c};margin-left:${i ? '-4px' : '0'};box-shadow:0 0 0 1.5px rgba(127,127,127,.5)`"></span></template></span>
                        <span class="truncate" :class="theme === th.id ? 'font-semibold' : ''" x-text="th.label"></span>
                    </button>
                </template>
            </div>
            <div class="mt-3 space-y-2.5">
                <div x-show="isGlass()">
                    <div class="flex justify-between text-gray-400 mb-1"><span>Transparantie</span><span x-text="Math.round((1 - alpha) * 100) + '%'"></span></div>
                    <input type="range" min="0.1" max="0.9" step="0.02" class="w-full" :value="alpha" @input="setAlpha($event.target.value)">
                </div>
                <label x-show="isGlass()" class="flex items-center justify-between cursor-pointer"><span>Liquid glass (lensrand)</span><input type="checkbox" :checked="lens" @change="setLens($event.target.checked)"></label>
                <div class="flex items-center justify-between"><span>Balk aan de</span>
                    <span class="flex gap-1">
                        <button class="px-2 py-0.5 rounded-full border cursor-pointer" :class="edge === 'left' ? 'bg-gray-700 border-gray-600' : 'border-transparent text-gray-400'" @click="setEdge('left')">links</button>
                        <button class="px-2 py-0.5 rounded-full border cursor-pointer" :class="edge === 'right' ? 'bg-gray-700 border-gray-600' : 'border-transparent text-gray-400'" @click="setEdge('right')">rechts</button>
                    </span></div>
                <template x-if="shell">
                    <div class="space-y-2.5">
                        <label class="flex items-center justify-between cursor-pointer"><span>Ruimte reserveren (zoals taakbalk)</span><input type="checkbox" :checked="reserve" @change="setReserve($event.target.checked)"></label>
                        <label class="flex items-center justify-between cursor-pointer"><span>Starten met Windows</span><input type="checkbox" :checked="shell.autostart" @change="setAutostart($event.target.checked)"></label>
                        <div class="flex items-center justify-between gap-2"><span>Sneltoets</span><input type="text" class="w-32 bg-gray-900 border border-gray-700 rounded px-2 py-1 text-right" :value="hotkey" @change="setHotkey($event.target.value)"></div>
                        <div x-show="hotkeyError" class="text-red-400 text-[11px]" x-text="hotkeyError"></div>
                        <div class="flex gap-2 pt-1">
                            <button class="flex-1 py-1 rounded border border-gray-600 cursor-pointer" @click="location.reload()"><i class="fa-solid fa-rotate mr-1"></i>Herladen</button>
                            <button class="flex-1 py-1 rounded border border-gray-600 cursor-pointer" @click="pdBar.quit()"><i class="fa-solid fa-power-off mr-1"></i>Afsluiten</button>
                        </div>
                    </div>
                </template>
                <label class="flex items-center justify-between cursor-pointer"><span>Windows-melding bij fout</span><input type="checkbox" :checked="nativeNotify" @change="setNativeNotify($event.target.checked)"></label>
                <div class="text-[10px] text-gray-500 pt-1 border-t border-gray-700" x-text="shell ? `Shell ${shell.version} · API ${shell.api}` : 'In de browser (geen shell)'"></div>
            </div>
        </section>
    </template>
</div>

{{-- ============================================================ notifications --}}
<div x-show="!panel && !chat && notes.length" x-cloak class="fixed top-[150px] flex flex-col gap-1.5 z-30"
     :style="edge === 'right' ? `right:${(expanded ? 300 : 64) + 4}px` : `left:${(expanded ? 300 : 64) + 4}px`">
    <template x-for="n in notes.slice(0, 6)" :key="n.id">
        <div data-bar-hit data-glass-panel class="note shadow-lg text-xs cursor-pointer"
             :class="n.kind === 'done' ? 'flex items-center gap-2 h-8 pl-1.5 pr-2 w-fit max-w-[250px] rounded-full' : 'w-[250px] p-2'"
             @click="noteOpen(n)">
            <div class="flex items-center gap-2 min-w-0">
                <span class="sa-status sa-xs grid place-items-center shrink-0" :class="noteIcon(n)[0]"><i class="fa-solid" :class="noteIcon(n)[1]"></i></span>
                <b class="text-[10px] text-gray-400 font-mono" x-text="n.ini"></b>
                <span class="truncate" :class="n.kind === 'done' ? 'text-gray-200' : 'font-semibold flex-1'" x-text="n.title"></span>
                <span class="text-[10px] text-gray-500 shrink-0" x-text="agoShort(n.at)"></span>
            </div>
            <template x-if="n.kind !== 'done'">
                <div>
                    <div class="text-gray-300 mt-1 ml-[30px] leading-snug" x-text="n.line"></div>
                    <div class="flex items-center gap-1 mt-1.5 ml-[26px]">
                        <button class="w-6 h-6 grid place-items-center text-gray-300 hover:text-white cursor-pointer" title="Open tab" @click.stop="noteOpen(n)"><i class="fa-solid fa-arrow-up-right-from-square text-[11px]"></i></button>
                        <button class="w-6 h-6 grid place-items-center text-gray-300 hover:text-white cursor-pointer" title="Wegklikken" @click.stop="dismiss(n)"><i class="fa-solid fa-xmark text-[11px]"></i></button>
                    </div>
                </div>
            </template>
        </div>
    </template>
    <div x-show="notes.length > 6" data-bar-hit class="text-[10px] pl-1 text-gray-300 cursor-pointer" @click="notes = []" x-text="`+${notes.length - 6} eerder · alles wissen`"></div>
</div>

<script src="/js/bar-bridge.js?v=1"></script>
<script src="/js/liquid-glass.js?v=1"></script>
<script>
function pdBarApp() {
    const LS = {
        get: (k, d) => { try { const v = localStorage.getItem(k); return v === null ? d : v; } catch (e) { return d; } },
        set: (k, v) => { try { localStorage.setItem(k, v); } catch (e) {} },
    };
    const csrf = () => document.querySelector('meta[name=csrf-token]')?.content;
    const W = { rail: 64, side: 300, tabs: 264, chat: 468, apps: 296, todo: 296, settings: 308, notes: 262 };

    return {
        loaded: false, workspace: null, sessions: [], apps: [], todo: { open: 0, overdue: 0, today: 0, items: [] }, usage: null,
        expanded: false, openSession: null, panel: null, chat: null, openApp: null,
        notes: [], _prev: null,
        shell: null,
        theme: LS.get('pd-bar-theme', 'follow'), alpha: parseFloat(LS.get('pd-bar-alpha', '0.46')), lens: LS.get('pd-bar-lens', '1') === '1',
        edge: LS.get('pd-bar-edge', 'left'), reserve: LS.get('pd-bar-reserve', '0') === '1', hotkey: LS.get('pd-bar-hotkey', 'Ctrl+Shift+Space'),
        nativeNotify: LS.get('pd-bar-native-notify', '1') === '1', hotkeyError: '',
        themes: [
            { id: 'follow', label: 'Zoals PocketDev', sw: ['#6b7280', '#9ca3af', '#e5e7eb'] },
            { id: 'classic', label: 'Classic', sw: ['#111827', '#1f2937', '#2563eb'] },
            { id: 'brutal-light', label: 'Brutalism licht', sw: ['#fafafa', '#0a0a0a', '#cafc03'] },
            { id: 'brutal-dark', label: 'Brutalism donker', sw: ['#0a0a0a', '#3f3f3f', '#cafc03'] },
            { id: 'glass', label: 'Glas bordeaux', sw: ['#603238', '#3a1c22', '#ffffff'] },
            { id: 'glass-warm', label: 'Glas warm', sw: ['#7a4a50', '#a67c80', '#ffffff'] },
            { id: 'glass-light', label: 'Glas licht', sw: ['#ffffff', '#efe9e6', '#2a1b1d'] },
            { id: 'glass-ultra', label: 'Glas ultra', sw: ['#c9b2a2', '#e8ddd4', '#ffffff'] },
            { id: 'glass-graphite', label: 'Glas grafiet', sw: ['#26282e', '#4a4c52', '#ffffff'] },
        ],

        async init() {
            this.shell = await pdBar.ready;
            if (this.shell) {
                pdBar.configure({ edge: this.edge, width: W.rail - 8, height_pct: 92, margin: 8, reserve: this.reserve });
                pdBar.shortcut(this.hotkey, () => { this.expanded = !this.expanded; pdBar.focus(); }).catch(e => this.hotkeyError = String(e));
            }
            await this.poll();
            this.$watch('expanded', () => this.relayout());
            this.$watch('panel', () => this.relayout());
            this.$watch('chat', () => this.relayout());
            this.$watch('notes', () => this.relayout());
            this.relayout();
            setInterval(() => { if (!document.hidden) this.notes = this.notes.filter(n => n.kind !== 'done' || Date.now() - n.at < 90000); }, 15000);
        },

        // ---------------------------------------------------------------- data
        async poll() {
            clearTimeout(this._t);
            try {
                const r = await fetch('/api/bar/state', { headers: { Accept: 'application/json' }, cache: 'no-store' });
                if (r.status === 401 || r.status === 419) { location.href = '/bar'; return; }
                if (r.ok) {
                    const d = await r.json();
                    this.diff(d.sessions);
                    Object.assign(this, { workspace: d.workspace, sessions: d.sessions, apps: d.apps, todo: d.todo, usage: d.usage, loaded: true });
                }
            } catch (e) {}
            this._t = setTimeout(() => this.poll(), document.hidden ? 15000 : 4000);
        },

        // Notifications from status changes between two polls
        diff(sessions) {
            const now = {};
            sessions.forEach(s => s.tabs.forEach(t => { if (t.type === 'chat') now[t.id] = { s, t }; }));
            if (this._prev) {
                for (const id in now) {
                    const { s, t } = now[id], before = this._prev.tabs[id];
                    if (!before) continue;
                    if (before.status === 'processing' && t.status === 'idle') this.push('done', s, t, 'Klaar');
                    if (before.status !== 'failed' && t.status === 'failed') {
                        this.push('fail', s, t, 'Gestopt met een fout');
                        if (this.nativeNotify) pdBar.notify(`${s.name}: fout`, t.label);
                    }
                    if ((before.subagents || 0) > (t.subagents || 0) && t.status !== 'processing') this.push('agent', s, t, 'Sub-agent klaar');
                }
            }
            this._prev = { tabs: Object.fromEntries(Object.entries(now).map(([k, v]) => [k, { status: v.t.status, subagents: v.t.subagents }])) };
        },
        push(kind, s, t, line) {
            this.notes = [{ id: kind + t.id + Date.now(), kind, ini: (s.label || '').slice(0, 2).toUpperCase(), title: kind === 'done' ? `${t.label}` : t.label,
                            line, at: Date.now(), sessionId: s.id, tabId: t.id }, ...this.notes.filter(n => n.tabId !== t.id)].slice(0, 30);
        },
        dismiss(n) { this.notes = this.notes.filter(x => x.id !== n.id); },
        noteOpen(n) { const s = this.sessions.find(x => x.id === n.sessionId); const t = s?.tabs.find(x => x.id === n.tabId); this.dismiss(n); if (s && t) this.openChat(s, t); },
        noteIcon(n) { return { done: ['sa-status-completed', 'fa-check'], fail: ['sa-status-failed', 'fa-triangle-exclamation'], agent: ['sa-status-completed', 'fa-robot'], ask: ['sa-status-ask', 'fa-question'] }[n.kind]; },

        // ---------------------------------------------------------------- navigation
        panelSession() { return this.panel?.type === 'tabs' ? this.sessions.find(s => s.id === this.panel.sessionId) : null; },
        toggleTabs(id, ev) {
            if (this.panel?.type === 'tabs' && this.panel.sessionId === id) { this.panel = null; return; }
            const top = Math.max(4, Math.min(ev.currentTarget.getBoundingClientRect().top - 8, window.innerHeight - 380));
            this.chat = null; this.panel = { type: 'tabs', sessionId: id, top };
        },
        openPanel(type) { this.chat = null; this.panel = this.panel?.type === type ? null : { type }; },
        async openChat(s, t) {
            try { await fetch(`/api/screens/${t.id}/activate`, { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' } }); } catch (e) {}
            s.last_active_screen_id = t.id;
            this.panel = null;
            this.chat = { sessionId: s.id, tabId: t.id, title: `${s.name} · ${t.label}`, color: s.color, icon: s.icon, src: `/session/${s.id}?bar=1&t=${Date.now()}` };
            pdBar.focus();
        },
        closeChat() { this.chat = null; },
        async newSession() {
            if (!this.workspace) return;
            const r = await fetch('/api/sessions', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' },
                body: JSON.stringify({ workspace_id: this.workspace.id, create_initial_chat: true }) });
            if (!r.ok) return;
            const s = await r.json();
            const first = (s.screens || [])[0];
            await this.poll();
            const mine = this.sessions.find(x => x.id === s.id);
            if (mine && first) this.openChat(mine, mine.tabs.find(t => t.id === first.id) || mine.tabs[0]);
        },
        async newTab(s) {
            const r = await fetch(`/api/sessions/${s.id}/screens/chat`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' }, body: '{}' });
            if (!r.ok) return;
            const screen = await r.json();
            await this.poll();
            const mine = this.sessions.find(x => x.id === s.id);
            const tab = mine?.tabs.find(t => t.id === screen.id);
            if (mine && tab) this.openChat(mine, tab);
        },
        async doneTodo(t) {
            t._done = true;
            await fetch(`/api/todos/task/${t.id}`, { method: 'PATCH', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' }, body: JSON.stringify({ done: true }) });
            setTimeout(() => this.poll(), 600);
        },
        openExternal(path) { pdBar.openExternal(new URL(path, location.origin).href); },

        // ---------------------------------------------------------------- window size + glass
        relayout() {
            this.$nextTick(() => {
                let w = this.expanded ? W.side : W.rail;
                if (this.chat) w += W.chat;
                else if (this.panel) w += W[this.panel.type] || 300;
                else if (this.notes.length) w += W.notes;
                pdBar.size(w);
                clearTimeout(this._g);
                this._g = setTimeout(() => this.applyGlass(), 160);
            });
        },
        isGlass() { return document.documentElement.getAttribute('data-theme') === 'glass'; },
        applyGlass() {
            if (!window.liquidGlass) return;
            if (this.isGlass() && this.lens) liquidGlass.apply('[data-glass-panel]', { bezel: 24, scale: 80, blur: 2.5 });
            else liquidGlass.clear();
        },

        // ---------------------------------------------------------------- settings
        setTheme(id) { this.theme = id; LS.set('pd-bar-theme', id); location.reload(); },
        setAlpha(v) {
            this.alpha = parseFloat(v); LS.set('pd-bar-alpha', String(this.alpha));
            const st = document.documentElement.style;
            st.setProperty('--g-a', this.alpha); st.setProperty('--g-a2', Math.min(1, this.alpha + .06)); st.setProperty('--g-an', this.alpha);
        },
        setLens(on) { this.lens = on; LS.set('pd-bar-lens', on ? '1' : '0'); this.applyGlass(); },
        setEdge(e) { this.edge = e; LS.set('pd-bar-edge', e); pdBar.configure({ edge: e, width: W.rail - 8, height_pct: 92, margin: 8, reserve: this.reserve }).then(() => this.relayout()); },
        setReserve(on) { this.reserve = on; LS.set('pd-bar-reserve', on ? '1' : '0'); pdBar.configure({ edge: this.edge, width: W.rail - 8, height_pct: 92, margin: 8, reserve: on }); },
        async setAutostart(on) { await pdBar.autostart(on); if (this.shell) this.shell.autostart = on; },
        setHotkey(v) { this.hotkey = v.trim(); LS.set('pd-bar-hotkey', this.hotkey); this.hotkeyError = ''; pdBar.shortcut(this.hotkey || null, () => { this.expanded = !this.expanded; pdBar.focus(); }).catch(e => this.hotkeyError = String(e)); },
        setNativeNotify(on) { this.nativeNotify = on; LS.set('pd-bar-native-notify', on ? '1' : '0'); if (on) pdBar.notify('PocketDev Bar', 'Meldingen staan aan'); },

        // ---------------------------------------------------------------- helpers
        statusSq(st, size = 'w-3.5 h-3.5', fs = 'text-[8px]') {
            const col = { idle: 'bg-green-600', processing: 'bg-blue-600', failed: 'bg-red-600' }[st] || 'bg-gray-600';
            const inner = st === 'processing'
                ? '<svg class="spin text-white" style="width:9px;height:9px" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" opacity=".25"/><path d="M12 2a10 10 0 0 1 10 10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>'
                : `<i class="fa-solid ${st === 'failed' ? 'fa-triangle-exclamation' : 'fa-check'} text-white ${fs}"></i>`;
            return `<span class="inline-flex items-center justify-center ${size} rounded-sm shrink-0 ${col}">${inner}</span>`;
        },
        tabSq(t) {
            if (t.type === 'panel') return `<span class="inline-flex items-center justify-center w-4 h-4 rounded-sm shrink-0 bg-purple-600"><i class="${t.icon} text-white text-[9px]"></i></span>`;
            return this.statusSq(t.status, 'w-4 h-4', 'text-[9px]');
        },
        todoBadge() { return this.todo.overdue || this.todo.today || 0; },
        usagePct() { return Math.min(100, Math.round(this.usage?.five_hour?.percent ?? 0)); },
        usageColor() { const p = this.usagePct(); return p >= 90 ? '#ef4444' : p >= 70 ? '#f59e0b' : '#10b981'; },
        usageTitle() { return this.usage?.five_hour ? `5-uurslimiet ${this.usagePct()}%` : 'Instellingen'; },
        ago(iso) {
            if (!iso) return '';
            const m = Math.round((Date.now() - new Date(iso)) / 60000);
            if (m < 1) return 'nu'; if (m < 60) return m + ' min'; if (m < 1440) return Math.round(m / 60) + ' u'; return Math.round(m / 1440) + ' d';
        },
        agoShort(ms) { const m = Math.round((Date.now() - ms) / 60000); return m < 1 ? 'nu' : m + 'm'; },
    };
}
</script>
<script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.15.8/dist/cdn.min.js"></script>
</body>
</html>

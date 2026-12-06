/* PocketDev Bar bridge (window.pdBar).
 *
 * The desktop shell (bar-shell/, a thin Tauri app) opens /bar and offers a FIXED set of
 * native functions (API level 1). Everything else lives in this server page, so new
 * features never need a new exe. In a normal browser pdBar.inShell is false and the
 * calls fall back to web equivalents (or do nothing).
 *
 *   await pdBar.ready                -> {version, api, os, server, autostart} | null
 *   pdBar.configure({edge, width, height_pct, margin, reserve})
 *   pdBar.size(width)                // CSS px
 *   pdBar.focus()
 *   pdBar.openExternal(url)          // default browser, never inside the bar
 *   pdBar.shortcut('Ctrl+J', fn)     // global hotkey; null = off
 *   pdBar.autostart(bool)
 *   pdBar.notify(title, body)        // web Notification (WebView2 supports it)
 *   pdBar.quit()                     // close the shell (there is no tray icon)
 *
 * Click-through: mark clickable parts with data-bar-hit. Outside them clicks go through
 * the transparent window to the app below; this script keeps the shell up to date.
 */
(function () {
  const T = window.__TAURI__;
  const inShell = !!(T && T.core);
  const call = (cmd, args) => inShell ? T.core.invoke(cmd, args || {}) : Promise.resolve(null);
  let shortcutHandler = null;

  const pdBar = {
    inShell,
    info: null,
    ready: inShell ? call('shell_info').then(i => (pdBar.info = i)).catch(() => null) : Promise.resolve(null),

    configure: layout => call('bar_configure', { layout }),
    size: width => call('bar_size', { width: Math.round(width) }),
    focus: () => call('bar_focus'),
    autostart: enabled => call('autostart_set', { enabled: !!enabled }),
    quit: () => call('shell_quit'),

    openExternal(url) {
      if (inShell) return call('open_external', { url });
      window.open(url, '_blank', 'noopener');
      return Promise.resolve();
    },

    shortcut(accelerator, fn) {
      shortcutHandler = fn || null;
      return call('shortcut_set', { accelerator: accelerator || null });
    },

    async notify(title, body) {
      if (!('Notification' in window)) return;
      if (Notification.permission === 'default') {
        try { await Notification.requestPermission(); } catch (e) {}
      }
      if (Notification.permission === 'granted') {
        try { new Notification(title, { body: body || '', silent: false }); } catch (e) {}
      }
    },
  };

  if (inShell) {
    T.event.listen('bar://shortcut', () => shortcutHandler && shortcutHandler());

    // ---- clickable regions -> shell (everything else clicks through)
    let queued = false;
    const send = () => {
      queued = false;
      const rects = [...document.querySelectorAll('[data-bar-hit]')]
        .map(el => el.getBoundingClientRect())
        .filter(r => r.width > 0 && r.height > 0)
        .map(r => ({ x: r.left, y: r.top, w: r.width, h: r.height }));
      call('bar_hit_regions', { rects }).catch(() => {});
    };
    const queue = () => { if (!queued) { queued = true; requestAnimationFrame(send); } };
    const ro = new ResizeObserver(queue);
    const watch = () => document.querySelectorAll('[data-bar-hit]').forEach(el => ro.observe(el));
    new MutationObserver(() => { watch(); queue(); })
      .observe(document.documentElement, { subtree: true, childList: true, attributes: true, attributeFilter: ['class', 'style', 'hidden'] });
    ['resize', 'transitionend', 'animationend'].forEach(ev => window.addEventListener(ev, queue, true));
    document.addEventListener('DOMContentLoaded', () => { watch(); queue(); });
    setInterval(queue, 2000); // safety net

    // ---- links to other origins / target=_blank open in the default browser
    document.addEventListener('click', e => {
      const a = e.target.closest && e.target.closest('a[href]');
      if (!a) return;
      const url = new URL(a.href, location.href);
      if (url.origin !== location.origin || a.target === '_blank') {
        e.preventDefault();
        pdBar.openExternal(url.href);
      }
    }, true);
  }

  window.pdBar = pdBar;
})();

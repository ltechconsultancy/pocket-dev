<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=yes, maximum-scale=5.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <script>
        // Perf beacon, part 1: collect long tasks from the very start (part 2 is at the end of <body>)
        window.__pdPerf = { longTasks: 0, longTaskMs: 0 };
        try {
            new PerformanceObserver((list) => {
                for (const e of list.getEntries()) { window.__pdPerf.longTasks++; window.__pdPerf.longTaskMs += e.duration; }
            }).observe({ type: 'longtask', buffered: true });
        } catch (e) { /* not supported (Safari) */ }
    </script>
    @include('partials.pwa-head')
    <title>PocketDev Chat</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])

    {{-- Global helpers --}}
    <script>
        // Title length constants (centralized for consistency)
        window.TITLE_MAX_LENGTH = 50;      // Maximum allowed characters
        window.TITLE_MOBILE_LENGTH = 25;   // Approximate mobile truncation point

        // Strip Alpine.js directives from HTML to prevent infinite re-initialization
        // loops when injected via x-html (e.g. code examples containing x-data, @click, etc.)
        window.stripAlpineDirectives = function(html) {
            return html.replace(/\s(?:x-(?:data|init|show|bind|on|text|html|model|for|if|transition|effect|ref|cloak|teleport|ignore|id|trap|collapse|intersect|mask|anchor)\b(?::[a-z0-9._-]+)?(?:\.[a-z0-9._-]+)*|@[a-z][a-z0-9._-]*(?:\.[a-z0-9._-]+)*|:[a-z][a-z0-9._-]*)(?:="[^"]*"|='[^']*')?/gi, '');
        };

        // Global helper to linkify file paths in HTML content
        window.linkifyFilePaths = function(html) {
            // Allowed paths from Laravel config (single source of truth)
            const allowedPaths = @json(config('ai.file_preview.allowed_paths', ['/var/www']));
            // Escape all regex metacharacters, then strip leading /
            const escapeRegex = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            const pathsPattern = allowedPaths.map(p => escapeRegex(p).replace(/^\//, '')).join('|');
            const filePathPattern = new RegExp(`((?:^|[^"'=\\w])((?:\\/(?:${pathsPattern})|\\.\\.\\/|\\.\\/|~\\/)[^\\s<>"'\`\\)]+\\.[a-zA-Z0-9]+))`, 'g');
            const escapeHtml = (text) => String(text)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');

            return html.replace(filePathPattern, (match, fullMatch, path) => {
                const prefix = fullMatch.startsWith(path) ? '' : fullMatch[0];
                return `${prefix}<a href="#" class="file-path-link" data-file-path="${escapeHtml(path)}"><i class="fa-regular fa-file-lines"></i>${escapeHtml(path)}</a>`;
            });
        };

        document.addEventListener('alpine:init', () => {
            Alpine.store('filePreview', {
                    // Stack of open files for nested navigation
                    stack: [],
                    loading: false,
                    copied: false,
                    copiedPath: false,
                    _copiedPathTimer: null,

                    // Edit mode state
                    editing: false,
                    editContent: '',
                    saving: false,
                    saveError: null,

                    // Track if already initialized (prevents duplicate listeners)
                    _initialized: false,
                    _popstateHandler: null,

                    // Initialize history handling for back button support
                    init() {
                        // Prevent double initialization (would add duplicate listeners)
                        if (this._initialized) {
                            if (window.debugLog) debugLog('filePreview.init() skipped - already initialized');
                            return;
                        }
                        this._initialized = true;
                        if (window.debugLog) debugLog('filePreview.init() - setting up popstate listener');

                        // Clean up orphaned history state (user navigated away and came back)
                        if (history.state?.filePreview) {
                            history.replaceState(null, '', location.href);
                        }

                        // Listen for browser back button
                        const store = this;
                        this._popstateHandler = (event) => {
                            // Ignore if no previews are open
                            if (!store.isOpen) return;

                            if (window.debugLog) debugLog('popstate event (filePreview)', {
                                state: event.state,
                                isOpen: store.isOpen,
                                stackDepth: store.stack.length
                            });

                            // Close preview when navigating back (regardless of state content)
                            // The popstate event itself signals "go back"
                            if (window.debugLog) debugLog('popstate: closing preview via back button');
                            store._closeStack();
                        };
                        window.addEventListener('popstate', this._popstateHandler);
                    },

                    // Computed-like getters for current file
                    get isOpen() { return this.stack.length > 0; },
                    get current() { return this.stack[this.stack.length - 1] || {}; },
                    get path() { return this.current.path || ''; },
                    get filename() { return this.current.filename || ''; },
                    get content() { return this.current.content || ''; },
                    get error() { return this.current.error || null; },
                    get isMarkdown() { return this.current.isMarkdown || false; },
                    get isHtml() { return this.current.isHtml || false; },
                    get sizeFormatted() { return this.current.sizeFormatted || ''; },
                    get renderedContent() { return this.current.renderedContent || ''; },
                    get highlightedContent() { return this.current.highlightedContent || ''; },
                    get sanitizedHtml() { return this.current.sanitizedHtml || ''; },
                    get isBinary() { return this.current.isBinary || false; },
                    get isImage() { return this.current.isImage || false; },
                    get isVideo() { return this.current.isVideo || false; },
                    get isPdf() { return this.current.isPdf || false; },
                    // Rendered visually (no text content / copy / edit)
                    get isMedia() { return this.isImage || this.isVideo || this.isPdf; },
                    get mediaUrl() {
                        if (!this.path || !this.isMedia) return '';
                        return '/api/file/media?path=' + encodeURIComponent(this.path);
                    },
                    get readable() { return this.current.readable || false; },
                    get stackDepth() { return this.stack.length; },

                    async open(filePath) {
                        if (window.debugLog) debugLog('filePreview.open() called', { filePath, stackDepth: this.stack.length });
                        // Cancel editing if opening a new file
                        if (this.editing) {
                            this.cancelEditing();
                        }
                        this.loading = true;
                        this.copied = false;
                        if (this._copiedPathTimer) { clearTimeout(this._copiedPathTimer); this._copiedPathTimer = null; }
                        this.copiedPath = false;

                        // Generate unique ID for this entry to handle race conditions
                        // (if user opens/closes files while fetch is in-flight)
                        const entryId = crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(16).slice(2)}`;

                        // Create new stack entry (placeholder while loading)
                        const entry = {
                            id: entryId,
                            path: filePath,
                            filename: filePath.split('/').pop(),
                            content: '',
                            error: null,
                            readable: false,
                            isBinary: false,
                            isImage: false,
                            isVideo: false,
                            isPdf: false,
                            isMarkdown: false,
                            isHtml: false,
                            sizeFormatted: '',
                            renderedContent: '',
                            highlightedContent: '',
                            sanitizedHtml: '',
                        };
                        this.stack.push(entry);

                        // Push history state for back button support
                        history.pushState({ filePreview: true, depth: this.stack.length }, '');

                        try {
                            if (window.debugLog) debugLog('filePreview: fetching file content');
                            const response = await fetch('/api/file/preview', {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                },
                                body: JSON.stringify({ path: filePath }),
                            });

                            const data = await response.json();
                            if (window.debugLog) debugLog('filePreview: response received', { exists: data.exists, error: data.error, size: data.size_formatted });

                            // Find the entry by ID (handles race condition if stack changed during fetch)
                            const entryIndex = this.stack.findIndex(e => e.id === entryId);
                            if (entryIndex === -1) {
                                // Entry was removed while we were fetching (user closed it)
                                if (window.debugLog) debugLog('filePreview: entry no longer in stack, discarding result');
                                return;
                            }

                            // Build the updated entry
                            const updatedEntry = { ...entry };
                            updatedEntry.readable = !!data.readable;

                            if (!data.exists) {
                                updatedEntry.error = 'File not found';
                            } else if (data.is_image || data.is_video || data.is_pdf) {
                                updatedEntry.isImage = !!data.is_image;
                                updatedEntry.isVideo = !!data.is_video;
                                updatedEntry.isPdf = !!data.is_pdf;
                                updatedEntry.filename = data.filename;
                                updatedEntry.sizeFormatted = data.size_formatted;
                            } else if (data.too_large) {
                                updatedEntry.error = data.error;
                                updatedEntry.sizeFormatted = data.size_formatted;
                            } else if (data.binary) {
                                updatedEntry.error = data.error;
                                updatedEntry.isBinary = true;
                            } else if (data.error) {
                                updatedEntry.error = data.error;
                            } else {
                                updatedEntry.content = data.content;
                                updatedEntry.filename = data.filename;
                                updatedEntry.sizeFormatted = data.size_formatted;
                                updatedEntry.isMarkdown = data.is_markdown;
                                updatedEntry.isHtml = data.is_html || false;

                                // Render content based on type
                                if (updatedEntry.isHtml) {
                                    // Inject target="_blank" for links - preserve existing <base href> if present
                                    let html = updatedEntry.content;
                                    if (/<base\s[^>]*href=/i.test(html)) {
                                        // Existing base tag with href - add target attribute to it
                                        html = html.replace(/<base(\s[^>]*)(href="[^"]*")([^>]*)>/i, '<base$1$2$3 target="_blank">');
                                    } else if (html.includes('<head>')) {
                                        html = html.replace('<head>', '<head><base target="_blank">');
                                    } else if (html.includes('<head ')) {
                                        html = html.replace(/<head([^>]*)>/, '<head$1><base target="_blank">');
                                    } else {
                                        html = '<base target="_blank">' + html;
                                    }
                                    updatedEntry.sanitizedHtml = html;
                                } else if (updatedEntry.isMarkdown) {
                                    let html = marked.parse(updatedEntry.content);
                                    html = window.linkifyFilePaths(html);
                                    updatedEntry.renderedContent = window.stripAlpineDirectives(html);
                                } else {
                                    // Syntax highlight then linkify
                                    const ext = data.extension;
                                    let highlighted;
                                    if (ext && hljs.getLanguage(ext)) {
                                        highlighted = hljs.highlight(updatedEntry.content, { language: ext }).value;
                                    } else {
                                        highlighted = hljs.highlightAuto(updatedEntry.content).value;
                                    }
                                    updatedEntry.highlightedContent = window.linkifyFilePaths(highlighted);
                                }
                            }

                            // Replace the entry in the stack to trigger Alpine reactivity
                            this.stack.splice(entryIndex, 1, updatedEntry);

                        } catch (err) {
                            console.error('File preview error:', err);
                            // Find entry by ID and replace with error (if still exists)
                            const entryIndex = this.stack.findIndex(e => e.id === entryId);
                            if (entryIndex !== -1) {
                                this.stack.splice(entryIndex, 1, { ...entry, error: 'Failed to load file' });
                            }
                        } finally {
                            this.loading = false;
                        }
                    },

                    // Internal: pop one item from the stack
                    _closeStack() {
                        if (this.editing) {
                            this.cancelEditing();
                        }
                        this.stack.pop();
                        this.copied = false;
                        if (this._copiedPathTimer) { clearTimeout(this._copiedPathTimer); this._copiedPathTimer = null; }
                        this.copiedPath = false;
                        if (window.debugLog) debugLog('filePreview._closeStack()', { remainingStack: this.stack.length });
                    },

                    // Close one preview (X button, Escape key)
                    // Uses history.back() to keep browser history in sync
                    close() {
                        if (this.stack.length === 0) return;
                        if (history.state?.filePreview) {
                            // Let popstate handler do the actual close
                            history.back();
                            return;
                        }
                        this._closeStack();
                    },

                    // Close triggered by popstate (back button) - don't manipulate history
                    closeFromHistory() {
                        if (this.stack.length === 0) return;
                        this._closeStack();
                    },

                    // Close all previews (backdrop click)
                    // Uses history.go() to clear all preview history entries
                    closeAll() {
                        if (this.stack.length === 0) return;
                        const depth = this.stack.length;
                        if (this.editing) {
                            this.cancelEditing();
                        }
                        this.stack = [];
                        this.copied = false;
                        if (this._copiedPathTimer) { clearTimeout(this._copiedPathTimer); this._copiedPathTimer = null; }
                        this.copiedPath = false;
                        if (window.debugLog) debugLog('filePreview.closeAll()');
                        if (history.state?.filePreview) {
                            // Go back through all preview history entries
                            history.go(-depth);
                        }
                    },

                    toggleFullscreen() {
                        const el = document.getElementById('file-preview-media');
                        if (!el) return;
                        if (document.fullscreenElement) {
                            document.exitFullscreen();
                        } else {
                            el.requestFullscreen?.();
                        }
                    },

                    // Download without leaving the app: a same-origin link with the download
                    // attribute (the server sends Content-Disposition: attachment). window.open
                    // opened an extra browser window without a back button in the PWA.
                    downloadFile() {
                        if (!this.path) return;
                        const a = document.createElement('a');
                        a.href = '/api/file/download?path=' + encodeURIComponent(this.path);
                        a.download = this.path.split('/').pop() || 'download';
                        a.style.display = 'none';
                        document.body.appendChild(a);
                        a.click();
                        setTimeout(() => a.remove(), 1000);
                    },

                    async copyContent() {
                        if (!this.content) return;
                        try {
                            await navigator.clipboard.writeText(this.content);
                            this.copied = true;
                            setTimeout(() => { this.copied = false; }, 1500);
                        } catch (err) {
                            console.error('Copy failed:', err);
                        }
                    },

                    async copyPath() {
                        if (!this.path) return;
                        try {
                            await navigator.clipboard.writeText(this.path);
                            if (this._copiedPathTimer) clearTimeout(this._copiedPathTimer);
                            this.copiedPath = true;
                            this._copiedPathTimer = setTimeout(() => {
                                this.copiedPath = false;
                                this._copiedPathTimer = null;
                            }, 1500);
                        } catch (err) {
                            console.error('Copy path failed:', err);
                        }
                    },

                    startEditing() {
                        // Allow editing empty files (content can be empty string)
                        if (this.error) return;
                        this.editContent = this.content ?? '';
                        this.editing = true;
                        this.saveError = null;
                        if (window.debugLog) debugLog('filePreview.startEditing()', { path: this.path });
                    },

                    cancelEditing() {
                        this.editing = false;
                        this.editContent = '';
                        this.saveError = null;
                        if (window.debugLog) debugLog('filePreview.cancelEditing()');
                    },

                    async saveFile() {
                        if (!this.editing || this.saving) return;

                        this.saving = true;
                        this.saveError = null;

                        try {
                            if (window.debugLog) debugLog('filePreview.saveFile()', { path: this.path, contentLength: this.editContent.length });

                            const response = await fetch('/api/file/write', {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                                },
                                body: JSON.stringify({
                                    path: this.path,
                                    content: this.editContent,
                                }),
                            });

                            const data = await response.json();

                            if (!response.ok || !data.success) {
                                this.saveError = data.error || 'Failed to save file';
                                if (window.debugLog) debugLog('filePreview.saveFile() error', { error: this.saveError });
                                return;
                            }

                            if (window.debugLog) debugLog('filePreview.saveFile() success', { bytesWritten: data.bytes_written });

                            // Update the current stack entry with new content
                            const currentEntry = this.stack[this.stack.length - 1];
                            if (currentEntry) {
                                currentEntry.content = this.editContent;
                                currentEntry.sizeFormatted = data.size_formatted;

                                // Re-render highlighted content
                                const ext = currentEntry.path.split('.').pop()?.toLowerCase();
                                if (currentEntry.isMarkdown) {
                                    let html = marked.parse(this.editContent);
                                    html = window.linkifyFilePaths(html);
                                    currentEntry.renderedContent = window.stripAlpineDirectives(html);
                                } else {
                                    let highlighted;
                                    if (ext && hljs.getLanguage(ext)) {
                                        highlighted = hljs.highlight(this.editContent, { language: ext }).value;
                                    } else {
                                        highlighted = hljs.highlightAuto(this.editContent).value;
                                    }
                                    currentEntry.highlightedContent = window.linkifyFilePaths(highlighted);
                                }

                                // Trigger reactivity by replacing the entry
                                this.stack.splice(this.stack.length - 1, 1, { ...currentEntry });
                            }

                            this.editing = false;
                            this.editContent = '';

                        } catch (err) {
                            console.error('Save file error:', err);
                            this.saveError = 'Failed to save file';
                            if (window.debugLog) debugLog('filePreview.saveFile() exception', { error: err.message });
                        } finally {
                            this.saving = false;
                        }
                    }
                });

            // Global helper for opening file preview
            window.openFilePreview = (path) => Alpine.store('filePreview').open(path);

            // Initialize filePreview store (sets up popstate listener for back button support)
            // Note: Alpine only auto-calls init() for components (x-data), not stores
            Alpine.store('filePreview').init();

            // Simple modal back button support
            // Pushes ONE history entry when first modal opens, closes ALL modals on back
            //
            // IMPORTANT — Modal-to-modal transitions (close A, open B) require both
            // state changes to happen synchronously in the same handler, before any
            // await/nextTick/rAF. Alpine batches x-effect callbacks via microtask, so
            // opened() can cancel the deferred history.back() timer set by closed().
            // If the open is deferred (behind await/nextTick/rAF), the timer fires
            // first and closes the new modal.
            Alpine.store('modalBackButton', {
                count: 0,
                _initialized: false,
                _handledBackNavigation: false,  // Flag to prevent chatApp from also handling
                _closeTimer: null,  // Deferred history.back() timer for modal transitions

                init() {
                    if (this._initialized) return;
                    this._initialized = true;

                    window.addEventListener('popstate', (event) => {
                        // Only handle if we have modals open and this isn't another store's state
                        if (this.count > 0 && !event.state?.filePreview) {
                            // Set flag so chatApp popstate handler knows we handled this
                            this._handledBackNavigation = true;
                            // Back button pressed - close all modals
                            window.dispatchEvent(new CustomEvent('close-all-modals'));
                            this.count = 0;
                            // Cancel any pending deferred history.back() to prevent double navigation
                            if (this._closeTimer) {
                                clearTimeout(this._closeTimer);
                                this._closeTimer = null;
                            }
                        }
                    });
                },

                opened() {
                    // Cancel any pending history.back() from a closing modal (modal-to-modal transition)
                    if (this._closeTimer) {
                        clearTimeout(this._closeTimer);
                        this._closeTimer = null;
                    }
                    const wasZero = this.count === 0;
                    this.count++;
                    if (wasZero && !history.state?.modalOpen) {
                        // First modal and no existing history entry - push one as buffer
                        history.pushState({ modalOpen: true }, '');
                    }
                },

                closed() {
                    if (this.count > 0) {
                        this.count--;
                        if (this.count === 0 && history.state?.modalOpen) {
                            // Defer history.back() to allow modal transitions (close one, open another)
                            // If opened() is called before this fires, the timer is cancelled
                            this._closeTimer = setTimeout(() => {
                                this._closeTimer = null;
                                if (this.count === 0 && history.state?.modalOpen) {
                                    // Last modal truly closed - clean up history entry
                                    history.back();
                                }
                            }, 0);
                        }
                    }
                }
            });
            Alpine.store('modalBackButton').init();

            // File attachments store for managing uploaded files in chat
            Alpine.store('attachments', {
                files: [],           // Array of { id, path, filename, size, sizeFormatted, uploading, progress, error }
                _xhrs: {},           // id -> { uploadId, xhr, cancelled } of a running upload (for cancel)
                _wakeLock: null,
                _lastNotified: null,
                _wakeListener: null,
                maxFileSizeMb: {{ config('uploads.max_size_mb', 250) }},  // From server config
                showModal: false,    // Global modal state - can be triggered from drag-and-drop

                get count() {
                    return this.files.filter(f => !f.error && !f.uploading).length;
                },

                get hasFiles() {
                    return this.count > 0;
                },

                get isUploading() {
                    return this.files.some(f => f.uploading);
                },

                // Overall % of running uploads (by bytes), for the attach button
                get uploadPercent() {
                    const up = this.files.filter(f => f.uploading);
                    const total = up.reduce((n, f) => n + (f.size || 0), 0);
                    if (!total) return 0;
                    return Math.floor(up.reduce((n, f) => n + (f.size || 0) * (f.progress || 0) / 100, 0) / total * 100);
                },

                get badgeText() {
                    if (this.count === 0) return '+';
                    if (this.count > 9) return '\u221E'; // infinity symbol
                    return this.count.toString();
                },

                async addFile(file) {
                    const id = Date.now() + '-' + Math.random().toString(36).substr(2, 9);

                    // Client-side file size validation
                    const maxSizeBytes = this.maxFileSizeMb * 1024 * 1024;
                    if (file.size > maxSizeBytes) {
                        const entry = {
                            id,
                            filename: file.name,
                            size: file.size,
                            sizeFormatted: this.formatSize(file.size),
                            path: null,
                            uploading: false,
                            error: `File too large. Maximum size is ${this.maxFileSizeMb}MB.`,
                        };
                        this.files.push(entry);
                        // Auto-open modal to show the error (especially for drag-and-drop)
                        this.showModal = true;
                        return;
                    }

                    const entry = {
                        id,
                        filename: file.name,
                        size: file.size,
                        sizeFormatted: this.formatSize(file.size),
                        path: null,
                        uploading: true,
                        progress: 0,
                        error: null,
                    };
                    this.files.push(entry);

                    // Chunked + resumable: a phone that suspends the app (background, screen off) only
                    // breaks the running chunk; on return we ask the server how much arrived and go on.
                    const uploadId = (crypto.randomUUID ? crypto.randomUUID() : (id + '-' + Date.now())).replace(/[^A-Za-z0-9-]/g, '');
                    const job = { uploadId, xhr: null, cancelled: false };
                    this._xhrs[id] = job;
                    this.keepAwake();
                    const patch = (fields) => {
                        const idx = this.files.findIndex(f => f.id === id);
                        if (idx !== -1) this.files[idx] = { ...this.files[idx], ...fields };
                        return idx !== -1;
                    };

                    try {
                        const onProgress = (loaded) => {
                            const pct = file.size ? Math.min(99, Math.floor((loaded / file.size) * 100)) : 0;
                            patch({ progress: pct });
                            this._notifyProgress(file, pct);
                        };
                        // Android Chrome: hand the upload to the browser so it goes on in the background
                        let data = await this.uploadBackground(file, job, onProgress, id);
                        if (!data || !data.done) {
                            data = await this.uploadInChunks(file, job, onProgress, (waiting) => patch({ paused: waiting }), data?.resume || []);
                        }
                        this._notifyProgress(file, 100);

                        if (!patch({ path: data.path, sizeFormatted: data.size_formatted, uploading: false, paused: false, progress: 100 })) {
                            // Entry was removed during upload - clean up orphaned server file
                            try {
                                await fetch('/api/file/delete', {
                                    method: 'POST',
                                    headers: { 'Content-Type': 'application/json' },
                                    body: JSON.stringify({ path: data.path }),
                                });
                            } catch (cleanupErr) {
                                console.warn('Failed to clean up orphaned upload:', cleanupErr);
                            }
                        }
                    } catch (err) {
                        this._notifyProgress(file, null);
                        if (err.cancelled) {
                            // Cancelled by the user: the entry is already gone
                            this.files = this.files.filter(f => f.id !== id);
                        } else if (patch({ uploading: false, paused: false, error: err.message })) {
                            // Auto-open modal to show the error
                            this.showModal = true;
                        }
                    } finally {
                        delete this._xhrs[id];
                        this._forgetBg(job.uploadId);
                        this.keepAwake();
                    }
                },

                chunkSize: 8 * 1024 * 1024,

                // ===== Android: Background Fetch =====
                // Chrome takes over the chunk requests: they keep going with the app in the background
                // or the screen off, with Chrome's own progress notification. Whatever did not arrive
                // (failure, other browser) is sent by uploadInChunks afterwards.

                async _swReg() {
                    if (!('serviceWorker' in navigator) || !('BackgroundFetchManager' in window)) return null;
                    try {
                        const reg = await Promise.race([navigator.serviceWorker.ready, new Promise(r => setTimeout(() => r(null), 3000))]);
                        return reg && reg.backgroundFetch ? reg : null;
                    } catch (e) {
                        return null;
                    }
                },

                async uploadBackground(file, job, onProgress, entryId) {
                    if (file.size < 16 * 1024 * 1024) return null; // small files: in-app is quicker
                    const reg = await this._swReg();
                    if (!reg) return null;

                    const count = Math.max(1, Math.ceil(file.size / this.chunkSize));
                    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
                    const requests = [];
                    for (let i = 0; i < count; i++) {
                        const start = i * this.chunkSize;
                        requests.push(new Request(this._chunkUrl(job, file, i), {
                            method: 'POST',
                            body: file.slice(start, Math.min(file.size, start + this.chunkSize)),
                            headers: { 'Content-Type': 'application/octet-stream', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                            credentials: 'same-origin',
                        }));
                    }

                    let bg;
                    try {
                        bg = await reg.backgroundFetch.fetch('upload-' + job.uploadId, requests, {
                            title: 'Uploaden: ' + file.name,
                            icons: [{ src: '/icons/icon-192.png', sizes: '192x192', type: 'image/png' }],
                        });
                    } catch (e) {
                        console.warn('[upload] Background Fetch refused, uploading in the app', e);
                        return null;
                    }
                    job.bg = bg;
                    job.background = true;
                    this._rememberBg({ entryId, uploadId: job.uploadId, filename: file.name, size: file.size });

                    const result = await this._watchBg(bg, onProgress);
                    if (job.cancelled) throw Object.assign(new Error('cancelled'), { cancelled: true });
                    try {
                        const st = await this._status(job);
                        if (st && st.done) return st;
                        return { resume: (st && st.received_chunks) || [] };
                    } catch (e) {
                        return { resume: [] };
                    } finally {
                        void result;
                    }
                },

                _watchBg(bg, onProgress) {
                    return new Promise((resolve) => {
                        const tick = () => {
                            if (onProgress && bg.uploadTotal) onProgress(bg.uploaded);
                            if (bg.result) {
                                bg.removeEventListener('progress', tick);
                                resolve(bg.result);
                            }
                        };
                        bg.addEventListener('progress', tick);
                        tick();
                    });
                },

                // Pending background uploads survive a page reload (the app was swiped away)
                _rememberBg(item) {
                    try {
                        const list = JSON.parse(localStorage.getItem('pd-bg-uploads') || '[]').filter(x => x.uploadId !== item.uploadId);
                        list.push({ ...item, at: Date.now() });
                        localStorage.setItem('pd-bg-uploads', JSON.stringify(list));
                    } catch (e) {}
                },

                _forgetBg(uploadId) {
                    try {
                        const list = JSON.parse(localStorage.getItem('pd-bg-uploads') || '[]').filter(x => x.uploadId !== uploadId);
                        localStorage.setItem('pd-bg-uploads', JSON.stringify(list));
                    } catch (e) {}
                },

                // After a reload: show background uploads again, and their result once Chrome is done
                async init() {
                    let list = [];
                    try { list = JSON.parse(localStorage.getItem('pd-bg-uploads') || '[]'); } catch (e) {}
                    list = list.filter(x => Date.now() - (x.at || 0) < 86400000);
                    if (!list.length) return;
                    const reg = await this._swReg();

                    for (const item of list) {
                        if (this.files.some(f => f.id === item.entryId)) continue; // still running in this page
                        const job = { uploadId: item.uploadId, xhr: null, cancelled: false };
                        const entry = {
                            id: item.entryId, filename: item.filename, size: item.size,
                            sizeFormatted: this.formatSize(item.size), path: null,
                            uploading: true, progress: 0, paused: false, error: null,
                        };
                        this.files.push(entry);
                        const patch = (fields) => {
                            const idx = this.files.findIndex(f => f.id === item.entryId);
                            if (idx !== -1) this.files[idx] = { ...this.files[idx], ...fields };
                            return idx !== -1;
                        };
                        this._xhrs[item.entryId] = job;

                        (async () => {
                            try {
                                const bg = reg ? await reg.backgroundFetch.get('upload-' + item.uploadId) : null;
                                if (bg) {
                                    job.bg = bg;
                                    await this._watchBg(bg, (loaded) => patch({ progress: Math.min(99, Math.floor((loaded / item.size) * 100)) }));
                                }
                                if (job.cancelled) return;
                                const st = await this._status(job);
                                if (st && st.done) {
                                    patch({ path: st.path, sizeFormatted: st.size_formatted, uploading: false, progress: 100 });
                                } else {
                                    // The file itself is gone with the closed page: it has to be picked again
                                    patch({ uploading: false, error: 'Upload onderbroken. Kies het bestand opnieuw.' });
                                    const form = new FormData();
                                    form.append('upload_id', item.uploadId);
                                    this._post('/api/file/upload-cancel', form, null).catch(() => {});
                                }
                            } catch (e) {
                                patch({ uploading: false, error: 'Upload onderbroken. Kies het bestand opnieuw.' });
                            } finally {
                                delete this._xhrs[item.entryId];
                                this._forgetBg(item.uploadId);
                            }
                        })();
                    }
                },

                // Notification with the percentage (uploads in the app; Background Fetch has its own)
                // Only for big files (>= 16 MB): a few-MB upload is done before a notification helps
                async _notifyProgress(file, pct) {
                    if (!file || file.size < 16 * 1024 * 1024) return;
                    const name = file.name;
                    try {
                        const busy = Object.values(this._xhrs).some(j => !j.background);
                        if (!('Notification' in window) || Notification.permission !== 'granted') return;
                        const reg = await navigator.serviceWorker?.getRegistration();
                        if (!reg) return;
                        if (pct === null || pct >= 100) {
                            (await reg.getNotifications({ tag: 'pd-upload' })).forEach(n => n.close());
                            if (pct === 100 && document.visibilityState !== 'visible') {
                                reg.showNotification('Upload klaar', { body: name, tag: 'pd-upload', icon: '/icons/icon-192.png', silent: true });
                            }
                            return;
                        }
                        if (!busy) return;
                        const step = Math.floor(pct / 5) * 5; // update every 5%
                        if (this._lastNotified === name + step) return;
                        this._lastNotified = name + step;
                        const bar = '▓'.repeat(Math.round(step / 10)) + '░'.repeat(10 - Math.round(step / 10));
                        reg.showNotification(`Uploaden ${step}%`, {
                            body: `${bar}  ${name}`, tag: 'pd-upload', icon: '/icons/icon-192.png',
                            silent: true, renotify: false,
                        });
                    } catch (e) {}
                },

                _post(url, form, job, onProgress) {
                    return new Promise((resolve, reject) => {
                        const xhr = new XMLHttpRequest();
                        if (job) job.xhr = xhr;
                        xhr.open('POST', url);
                        xhr.setRequestHeader('Accept', 'application/json');
                        if (form instanceof Blob) xhr.setRequestHeader('Content-Type', 'application/octet-stream');
                        const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
                        if (csrf) xhr.setRequestHeader('X-CSRF-TOKEN', csrf);
                        if (onProgress) xhr.upload.onprogress = (e) => onProgress(e.loaded);
                        xhr.onload = () => {
                            let data = null;
                            try { data = JSON.parse(xhr.responseText); } catch (e) {}
                            resolve({ status: xhr.status, data });
                        };
                        xhr.onerror = () => reject(Object.assign(new Error('network'), { network: true }));
                        xhr.ontimeout = xhr.onerror;
                        xhr.onabort = () => reject(Object.assign(new Error('cancelled'), { cancelled: true }));
                        xhr.send(form);
                    });
                },

                // Wait until the app is visible and online again (phones pause background tabs)
                _waitUntilResumable(job) {
                    return new Promise((resolve) => {
                        const check = () => {
                            if (job.cancelled || (document.visibilityState === 'visible' && navigator.onLine !== false)) {
                                document.removeEventListener('visibilitychange', check);
                                window.removeEventListener('online', check);
                                clearInterval(timer);
                                resolve();
                            }
                        };
                        const timer = setInterval(check, 2000);
                        document.addEventListener('visibilitychange', check);
                        window.addEventListener('online', check);
                        check();
                    });
                },

                _chunkUrl(job, file, index) {
                    const q = new URLSearchParams({
                        upload_id: job.uploadId, filename: file.name, total_size: String(file.size),
                        chunk_size: String(this.chunkSize), index: String(index),
                    });
                    return '/api/file/upload-chunk?' + q.toString();
                },

                async _status(job) {
                    const form = new FormData();
                    form.append('upload_id', job.uploadId);
                    const res = await this._post('/api/file/upload-status', form, null);
                    return res.status === 200 ? res.data : null;
                },

                // Send the chunks the server does not have yet (all of them the first time)
                async uploadInChunks(file, job, onProgress, onPaused, have = []) {
                    const count = Math.max(1, Math.ceil(file.size / this.chunkSize));
                    const done = new Set(have);
                    let failures = 0;
                    const sentBytes = () => [...done].reduce((n, i) => n + Math.min(this.chunkSize, file.size - i * this.chunkSize), 0);

                    while (true) {
                        if (job.cancelled) throw Object.assign(new Error('cancelled'), { cancelled: true });
                        const index = [...Array(count).keys()].find(i => !done.has(i));
                        if (index === undefined) {
                            // All sent: the server has the file (status gives the path)
                            const st = await this._status(job);
                            if (st && st.done) return st;
                            throw new Error('Upload failed (incomplete on server)');
                        }
                        const start = index * this.chunkSize;
                        const blob = file.slice(start, Math.min(file.size, start + this.chunkSize));
                        const base = sentBytes();

                        let res;
                        try {
                            res = await this._post(this._chunkUrl(job, file, index), blob, job, (loaded) => onProgress(base + loaded));
                        } catch (err) {
                            if (err.cancelled || job.cancelled) throw Object.assign(new Error('cancelled'), { cancelled: true });
                            // Network gone or app suspended: wait, then continue with what the server lacks
                            if (++failures > 30) throw new Error('Upload failed (network error)');
                            onPaused(true);
                            await new Promise(r => setTimeout(r, Math.min(15000, 1000 * failures)));
                            await this._waitUntilResumable(job);
                            try {
                                const st = await this._status(job);
                                if (st && st.done) { onPaused(false); return st; }
                                if (st) (st.received_chunks || []).forEach(i => done.add(i));
                            } catch (e) {
                                if (e.cancelled) throw e;
                            }
                            onPaused(false);
                            continue;
                        }

                        if (res.status >= 200 && res.status < 300 && res.data && res.data.success) {
                            failures = 0;
                            if (res.data.done) return res.data;
                            (res.data.received_chunks || [index]).forEach(i => done.add(i));
                            onProgress(sentBytes());
                            continue;
                        }
                        if (res.status === 400 && ++failures <= 30) continue; // chunk arrived cut off: resend
                        let msg = (res.data && (res.data.message || res.data.error)) || null;
                        if (!msg) {
                            msg = res.status === 413 ? 'File too large for server to process.'
                                : res.status === 422 ? 'File too large. Maximum size is {{ config("uploads.max_size_mb", 250) }}MB.'
                                : `Upload failed (${res.status})`;
                        }
                        throw new Error(msg);
                    }
                },

                // Keep the screen on while uploading (a phone that sleeps pauses the upload)
                async keepAwake() {
                    const busy = Object.keys(this._xhrs).length > 0;
                    try {
                        if (busy && !this._wakeLock && 'wakeLock' in navigator && document.visibilityState === 'visible') {
                            this._wakeLock = await navigator.wakeLock.request('screen');
                            this._wakeLock.addEventListener('release', () => { this._wakeLock = null; });
                            if (!this._wakeListener) {
                                this._wakeListener = () => { if (document.visibilityState === 'visible') this.keepAwake(); };
                                document.addEventListener('visibilitychange', this._wakeListener);
                            }
                        } else if (!busy && this._wakeLock) {
                            await this._wakeLock.release();
                            this._wakeLock = null;
                        }
                    } catch (e) {
                        // Wake lock not allowed (battery saver, iOS < 16.4): upload still resumes on return
                    }
                },

                // Stop a running upload and drop what reached the server
                cancelUpload(id) {
                    const job = this._xhrs[id];
                    this.files = this.files.filter(f => f.id !== id);
                    if (!job) return;
                    job.cancelled = true;
                    if (job.xhr) job.xhr.abort();
                    if (job.bg) job.bg.abort().catch(() => {});
                    this._forgetBg(job.uploadId);
                    const form = new FormData();
                    form.append('upload_id', job.uploadId);
                    this._post('/api/file/upload-cancel', form, null).catch(() => {});
                },

                async removeFile(id) {
                    const file = this.files.find(f => f.id === id);
                    if (file && file.uploading) {
                        this.cancelUpload(id);
                        return;
                    }
                    if (file && file.path) {
                        // Delete from server
                        try {
                            await fetch('/api/file/delete', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({ path: file.path }),
                            });
                        } catch (err) {
                            console.warn('Failed to delete file from server:', err);
                        }
                    }
                    this.files = this.files.filter(f => f.id !== id);
                },

                clear(deleteFromServer = true) {
                    Object.keys(this._xhrs).forEach(id => this.cancelUpload(id));
                    // Optionally delete files from server (skip when sending - keep files for Claude to read)
                    if (deleteFromServer) {
                        this.files.forEach(async (file) => {
                            if (file.path) {
                                try {
                                    await fetch('/api/file/delete', {
                                        method: 'POST',
                                        headers: { 'Content-Type': 'application/json' },
                                        body: JSON.stringify({ path: file.path }),
                                    });
                                } catch (err) {
                                    console.warn('Failed to delete file:', err);
                                }
                            }
                        });
                    }
                    this.files = [];
                },

                getFilePaths() {
                    return this.files
                        .filter(f => f.path && !f.error && !f.uploading)
                        .map(f => f.path);
                },

                formatSize(bytes) {
                    if (bytes >= 1048576) return (bytes / 1048576).toFixed(1) + ' MB';
                    if (bytes >= 1024) return (bytes / 1024).toFixed(1) + ' KB';
                    return bytes + ' B';
                },
            });
        });
    </script>

    <script src="https://cdn.jsdelivr.net/npm/marked@15.0.7/marked.min.js"
            integrity="sha384-H+hy9ULve6xfxRkWIh/YOtvDdpXgV2fmAGQkIDTxIgZwNoaoBal14Di2YTMR6MzR"
            crossorigin="anonymous"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/styles/github-dark.min.css">
    {{-- highlight.js comes from the Vite bundle (resources/js/app.js sets window.hljs).
         Mermaid (~2.6 MB) is NOT loaded up front: window.loadMermaid() fetches it the first
         time a diagram has to be rendered. Loading both synchronously in <head> cost ~0.9 s
         of main-thread time on every page load on a phone. --}}
    <!--
        ===================================================================================
        MERMAID DARK THEME CONFIGURATION
        ===================================================================================

        This configuration ensures Mermaid diagrams render correctly in PocketDev's dark UI.

        WHY 'base' THEME:
        - Only the 'base' theme allows full customization via themeVariables
        - Other themes (dark, forest, etc.) have hardcoded values that can't be overridden
        - Source: https://mermaid.js.org/config/theming.html

        WHY htmlLabels: false:
        - By default, Mermaid uses <foreignObject> with HTML <span> elements for text
        - This makes CSS styling difficult because the text isn't in SVG <text> elements
        - Setting htmlLabels: false forces pure SVG <text> elements
        - Source: https://github.com/mermaid-js/mermaid/issues/2688

        WHY themeCSS:
        - Mermaid embeds inline styles in the SVG that override external CSS
        - themeCSS injects rules directly into Mermaid's rendering context
        - We use !important to override Mermaid's inline styles
        - Source: https://mermaid.js.org/config/schema-docs/config.html

        COLOR PALETTE (Tailwind Gray):
        - #1f2937 (gray-800) - darkest, used for backgrounds
        - #374151 (gray-700) - medium dark, used for node fills
        - #4b5563 (gray-600) - medium, used for secondary elements
        - #6b7280 (gray-500) - borders and strokes
        - #9ca3af (gray-400) - lines and subtle elements
        - #e5e7eb (gray-200) - text color (light on dark)

        DIAGRAM-SPECIFIC VARIABLES:
        - Some diagram types ignore general themeVariables and need specific ones
        - Flowcharts need: mainBkg, nodeTextColor (not just primaryColor)
        - State diagrams need: labelColor, altBackground
        - Class diagrams need: classText
        - Git graphs need: git0-7, gitBranchLabel0-7, commitLabelBackground
        - Pie charts need: pie1-12 (distinct colors for segments)

        KNOWN ISSUES:
        - Git graph branch labels may still show white backgrounds in some versions
        - Workaround: inspect rendered SVG for class names and add to themeCSS

        SOURCES:
        - https://mermaid.js.org/config/theming.html
        - https://github.com/mermaid-js/mermaid/blob/develop/docs/syntax/gitgraph.md
        - https://forum.obsidian.md/t/mermaid-dark-light-theme-css-snippet/73147
        - https://discourse.devontechnologies.com/t/mermaid-dark-theme-tutorial/66935
        ===================================================================================
    -->
    <script>
        // Lazy Mermaid loader: returns a promise for window.mermaid (initialized), or
        // rejects when the CDN can't be reached. Loaded once, on the first diagram.
        window._mermaidSrc = 'https://cdn.jsdelivr.net/npm/mermaid@11.4.1/dist/mermaid.min.js';
        window._mermaidIntegrity = 'sha384-rbtjAdnIQE/aQJGEgXrVUlMibdfTSa4PQju4HDhN3sR2PmaKFzhEafuePsl9H/9I';
        window.loadMermaid = function() {
            if (window._mermaidPromise) return window._mermaidPromise;
            window._mermaidPromise = new Promise((resolve, reject) => {
                const el = document.createElement('script');
                el.src = window._mermaidSrc;
                el.integrity = window._mermaidIntegrity;
                el.crossOrigin = 'anonymous';
                el.async = true;
                el.onload = () => {
                    if (typeof mermaid === 'undefined') return reject(new Error('Mermaid did not load'));
                    window._initMermaid();
                    resolve(window.mermaid);
                };
                el.onerror = () => reject(new Error('Mermaid could not be loaded'));
                document.head.appendChild(el);
            }).catch((err) => {
                window._mermaidPromise = null; // allow a retry later (e.g. after being offline)
                throw err;
            });
            return window._mermaidPromise;
        };
        window._initMermaid = function() {
            mermaid.initialize({
                startOnLoad: false,
                theme: 'base',  // Only 'base' allows full customization
                securityLevel: 'strict',
                fontFamily: 'ui-sans-serif, system-ui, sans-serif',

                // Use pure SVG <text> elements instead of foreignObject/HTML
                // This gives us better CSS control over text styling
                flowchart: { htmlLabels: false },

                // Inject CSS directly into Mermaid's rendering context
                // Required because Mermaid applies inline styles that override external CSS
                themeCSS: `
                    /* Flowchart nodes and labels */
                    .nodeLabel, .edgeLabel, .label { color: #e5e7eb !important; }
                    .node rect, .node circle, .node ellipse, .node polygon, .node path { fill: #374151 !important; stroke: #6b7280 !important; }
                    .cluster rect { fill: #1f2937 !important; stroke: #4b5563 !important; }
                    /* Flowchart edge labels - make background fully transparent */
                    .edgeLabel .label rect, .edgeLabel rect.background { fill: transparent !important; opacity: 0 !important; }

                    /* Force all SVG text to be light colored - EXCEPT mindmap which uses dark text on colored nodes */
                    text:not([class*="section-"]), tspan { fill: #e5e7eb !important; }
                    /* Mind map uses white text on 500-shade backgrounds */
                    [class*="section-"] text { fill: #ffffff !important; }

                    /* State diagram */
                    .statediagram-state rect { fill: #374151 !important; }
                    .stateLabel { fill: #e5e7eb !important; }

                    /* Git graph - branch labels (solid background, not transparent) */
                    .branchLabelBkg { fill: #374151 !important; fill-opacity: 1 !important; stroke: #6b7280 !important; }
                    .branchLabel { fill: #374151 !important; fill-opacity: 1 !important; }
                    .branchLabel rect { fill: #374151 !important; fill-opacity: 1 !important; stroke: #6b7280 !important; }
                    .branchLabel text, .branch-label text { fill: #e5e7eb !important; }
                    .gitTitleLabel { fill: #e5e7eb !important; }
                    /* Branch name labels on the diagram itself */
                    g.branch-label rect { fill: #374151 !important; fill-opacity: 1 !important; stroke: #6b7280 !important; }
                    g.branch-label text { fill: #e5e7eb !important; }

                    /* Git graph - commit and tag labels (override Mermaid's opacity: 0.5) */
                    .commit-label-bkg { fill: #374151 !important; fill-opacity: 1 !important; opacity: 1 !important; stroke: #6b7280 !important; }
                    .commit-label { fill: #e5e7eb !important; }
                    .tag-label-bkg { fill: #374151 !important; fill-opacity: 1 !important; opacity: 1 !important; stroke: #6b7280 !important; }
                    .tag-label { fill: #e5e7eb !important; }
                    /* Git graph - HIGHLIGHT commits (gray fill, red border to stand out) */
                    .commit-highlight-outer { fill: #374151 !important; stroke: #ef4444 !important; stroke-width: 2px !important; rx: 6 !important; ry: 6 !important; }
                    .commit-highlight-inner { fill: #374151 !important; stroke: none !important; }

                    /* Sequence diagram - loop/alt/opt boxes (labelBox can be rect or polygon) */
                    .loopLine { stroke: #6b7280 !important; }
                    .loopText, .loopText tspan { fill: #e5e7eb !important; }
                    .labelBox { fill: #374151 !important; stroke: #6b7280 !important; }
                    polygon.labelBox { fill: #374151 !important; stroke: #6b7280 !important; }
                    .labelText { fill: #e5e7eb !important; }

                    /* ER Diagram - clean relationship labels (no background) */
                    .er.relationshipLabel { fill: #e5e7eb !important; }
                    .er.relationshipLabelBox, .relationshipLabelBox { fill: transparent !important; stroke: none !important; background: transparent !important; }
                    .er.entityBox { fill: #374151 !important; stroke: #6b7280 !important; }
                    .er.attributeBoxEven { fill: #374151 !important; }
                    .er.attributeBoxOdd { fill: #4b5563 !important; }

                    /* Requirement Diagram - fix white label box */
                    .reqBox { fill: #374151 !important; stroke: #6b7280 !important; }
                    .reqTitle, .reqTitle tspan { fill: #e5e7eb !important; }
                    .reqLabelBox { fill: #374151 !important; stroke: #6b7280 !important; }
                    .reqLabel, .relationshipLabel { fill: #e5e7eb !important; }
                    g.requirement rect, g.element rect { fill: #374151 !important; stroke: #6b7280 !important; }
                    g.relationship rect { fill: #374151 !important; stroke: #6b7280 !important; }
                    g.relationship text { fill: #e5e7eb !important; }
                    rect[fill="white"], rect[fill="#ffffff"] { fill: #374151 !important; }

                    /* Packet Diagram - fix text visibility (target actual Mermaid classes) */
                    .packetBlock { fill: #374151 !important; stroke: #6b7280 !important; }
                    .packetLabel { fill: #e5e7eb !important; }
                    .packetByte { fill: #e5e7eb !important; }
                    .packetByte.start, .packetByte.end { fill: #9ca3af !important; }
                    .packetTitle { fill: #e5e7eb !important; }

                    /* Architecture Diagram - improve border and text visibility */
                    .architecture-service { fill: #374151 !important; stroke: #60a5fa !important; stroke-width: 2px !important; }
                    .architecture-service text, .architecture-service tspan { fill: #e5e7eb !important; font-size: 14px !important; font-weight: 300 !important; font-style: normal !important; }
                    .architecture-group { fill: transparent !important; stroke: #9ca3af !important; stroke-width: 2px !important; stroke-dasharray: 8 4 !important; }
                    .architecture-edge { stroke: #9ca3af !important; stroke-width: 1.5px !important; }
                    .node-bkg { stroke: #9ca3af !important; }
                    /* Architecture labels - smaller font, lighter weight (prevent word-art look) */
                    [id*="architecture"] text, [aria-roledescription="architecture"] text { font-size: 14px !important; font-weight: 300 !important; font-style: normal !important; }

                    /* Sankey Diagram - brighter flow colors */
                    .sankey-node rect { fill: #3b82f6 !important; stroke: #1d4ed8 !important; }
                    .sankey-link { opacity: 0.6 !important; }
                    .sankey-link-path { stroke-opacity: 0.6 !important; }

                    /* Generic label elements (fallback selectors) */
                    .labelRect { fill: #374151 !important; stroke: #6b7280 !important; }
                    .labelText { fill: #e5e7eb !important; }
                    .label rect { fill: #374151 !important; }
                `,

                themeVariables: {
                    // === CORE DARK MODE ===
                    darkMode: true,
                    background: '#1f2937',

                    // === PRIMARY COLORS (used by most diagram types) ===
                    primaryColor: '#374151',        // Node backgrounds
                    primaryTextColor: '#e5e7eb',    // Text on primary elements
                    primaryBorderColor: '#6b7280',  // Borders
                    secondaryColor: '#4b5563',
                    secondaryTextColor: '#e5e7eb',
                    secondaryBorderColor: '#6b7280',
                    tertiaryColor: '#1f2937',
                    tertiaryTextColor: '#e5e7eb',

                    // === GENERIC ===
                    lineColor: '#9ca3af',
                    textColor: '#e5e7eb',

                    // === FLOWCHART ===
                    // Flowcharts use these instead of primaryColor
                    mainBkg: '#374151',              // Node fill (critical for flowcharts!)
                    nodeTextColor: '#e5e7eb',        // Text inside nodes
                    nodeBorder: '#6b7280',
                    clusterBkg: '#1f2937',           // Subgraph background
                    clusterBorder: '#4b5563',
                    edgeLabelBackground: 'transparent',  // No background on edge labels (cleaner)
                    titleColor: '#e5e7eb',

                    // === CLASS DIAGRAM ===
                    classText: '#e5e7eb',            // Text in class boxes

                    // === STATE DIAGRAM ===
                    labelColor: '#e5e7eb',           // State labels
                    altBackground: '#374151',        // Alternate state background

                    // === SEQUENCE DIAGRAM ===
                    actorBkg: '#374151',
                    actorTextColor: '#e5e7eb',
                    actorBorder: '#6b7280',
                    signalColor: '#9ca3af',
                    signalTextColor: '#e5e7eb',
                    labelBoxBkgColor: '#374151',
                    labelBoxBorderColor: '#6b7280',
                    labelTextColor: '#e5e7eb',
                    loopTextColor: '#e5e7eb',
                    noteBkgColor: '#4b5563',
                    noteTextColor: '#e5e7eb',
                    noteBorderColor: '#6b7280',
                    activationBkgColor: '#4b5563',
                    activationBorderColor: '#6b7280',

                    // === UNIFIED COLOR PALETTE (500 shades) ===
                    // Darker, more saturated colors for good contrast with dark text
                    // Used consistently across pie, git, timeline, mindmap, sankey, xy charts

                    // === PIE CHART ===
                    pie1: '#3b82f6',   // blue-500
                    pie2: '#10b981',   // emerald-500
                    pie3: '#ec4899',   // pink-500
                    pie4: '#f59e0b',   // amber-500
                    pie5: '#8b5cf6',   // violet-500
                    pie6: '#f97316',   // orange-500
                    pie7: '#14b8a6',   // teal-500
                    pie8: '#ef4444',   // red-500
                    pie9: '#6366f1',   // indigo-500
                    pie10: '#22c55e',  // green-500
                    pie11: '#d946ef',  // fuchsia-500
                    pie12: '#0ea5e9',  // sky-500
                    pieStrokeColor: '#1f2937',
                    pieTitleTextColor: '#e5e7eb',
                    pieLegendTextColor: '#e5e7eb',
                    pieSectionTextColor: '#ffffff',  // White text on 500-shade segments

                    // === GIT GRAPH ===
                    // Branch line colors (using same 500-shade palette)
                    git0: '#3b82f6',   // blue-500 - main branch
                    git1: '#10b981',   // emerald-500 - feature branches
                    git2: '#ec4899',   // pink-500
                    git3: '#f59e0b',   // amber-500
                    git4: '#8b5cf6',   // violet-500
                    git5: '#f97316',   // orange-500
                    git6: '#14b8a6',   // teal-500
                    git7: '#ef4444',   // red-500
                    // Branch label text colors (white text on 500-shade backgrounds)
                    gitBranchLabel0: '#ffffff',
                    gitBranchLabel1: '#ffffff',
                    gitBranchLabel2: '#ffffff',
                    gitBranchLabel3: '#ffffff',
                    gitBranchLabel4: '#ffffff',
                    gitBranchLabel5: '#ffffff',
                    gitBranchLabel6: '#ffffff',
                    gitBranchLabel7: '#ffffff',
                    // Commit labels
                    commitLabelColor: '#e5e7eb',
                    commitLabelBackground: '#374151',
                    // Tag labels
                    tagLabelBackground: '#374151',
                    tagLabelBorder: '#6b7280',
                    tagLabelColor: '#e5e7eb',

                    // === ER DIAGRAM ===
                    attributeBackgroundColorEven: '#374151',
                    attributeBackgroundColorOdd: '#4b5563',

                    // === REQUIREMENT DIAGRAM ===
                    requirementBackground: '#374151',
                    requirementBorderColor: '#6b7280',
                    requirementTextColor: '#e5e7eb',
                    relationColor: '#9ca3af',
                    relationLabelBackground: '#374151',
                    relationLabelColor: '#e5e7eb',

                    // === SANKEY DIAGRAM ===
                    // Use 500-shade colors for nodes, semi-transparent for flows
                    sankeyNodeColor: '#3b82f6',
                    sankeyLinkColor: '#3b82f6',

                    // === MINDMAP ===
                    // Uses cScale colors (same as timeline) for branch colors

                    // === TIMELINE / MINDMAP / XY CHART ===
                    // Period and category colors (unified 500-shade palette)
                    cScale0: '#3b82f6',  // blue-500
                    cScale1: '#10b981',  // emerald-500
                    cScale2: '#ec4899',  // pink-500
                    cScale3: '#f59e0b',  // amber-500
                    cScale4: '#8b5cf6',  // violet-500
                    cScale5: '#f97316',  // orange-500
                    cScale6: '#14b8a6',  // teal-500
                    cScale7: '#ef4444',  // red-500
                    cScale8: '#6366f1',  // indigo-500
                    cScale9: '#22c55e',  // green-500
                    cScale10: '#d946ef', // fuchsia-500
                    cScale11: '#0ea5e9', // sky-500
                    cScaleLabel0: '#ffffff',  // white text on 500-shade backgrounds
                    cScaleLabel1: '#ffffff',
                    cScaleLabel2: '#ffffff',
                    cScaleLabel3: '#ffffff',
                    cScaleLabel4: '#ffffff',
                    cScaleLabel5: '#ffffff',
                    cScaleLabel6: '#ffffff',
                    cScaleLabel7: '#ffffff',
                    cScaleLabel8: '#ffffff',
                    cScaleLabel9: '#ffffff',
                    cScaleLabel10: '#ffffff',
                    cScaleLabel11: '#ffffff',

                    // === XY CHART specific ===
                    xyChart: {
                        plotColorPalette: '#3b82f6,#10b981,#ec4899,#f59e0b,#8b5cf6,#f97316,#14b8a6,#ef4444'
                    }
                }
            });
        };
    </script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css"
          integrity="sha512-DTOQO9RWCH3ppGqcWaEA1BIZOC6xxalwEsw9c2QQeAIftl+Vegovlnee1c9QX4TctnWMn13TZye+giMm8e2LwA=="
          crossorigin="anonymous" referrerpolicy="no-referrer" />

    <style>
        /* Hide elements until Alpine.js initializes */
        [x-cloak] { display: none !important; }

        .markdown-content { line-height: 1.6; overflow-wrap: break-word; word-wrap: break-word; }
        .markdown-content h1 { font-size: 1.5em; font-weight: bold; margin: 1em 0 0.5em; }
        .markdown-content h2 { font-size: 1.3em; font-weight: bold; margin: 1em 0 0.5em; }
        .markdown-content h3 { font-size: 1.1em; font-weight: bold; margin: 1em 0 0.5em; }
        .markdown-content p { margin: 0.5em 0; }
        .markdown-content ul, .markdown-content ol { margin: 0.5em 0; padding-left: 2em; }
        .markdown-content li { margin: 0.25em 0; }
        .markdown-content code { background: #374151; padding: 0.2em 0.4em; border-radius: 0.25em; font-size: 0.9em; }
        .markdown-content pre { background: #1f2937; padding: 1em; border-radius: 0.5em; overflow-x: auto; margin: 1em 0; }
        .markdown-content pre code { background: none; padding: 0; }
        .markdown-content blockquote { border-left: 4px solid #4b5563; padding-left: 1em; margin: 1em 0; color: #9ca3af; }
        .markdown-content a { color: #60a5fa; text-decoration: underline; }
        .markdown-content table { border-collapse: collapse; margin: 1em 0; width: max-content; min-width: 100%; }
        .markdown-content th, .markdown-content td { border: 1px solid #4b5563; padding: 0.5em; text-align: left; white-space: nowrap; }
        .markdown-content th { background: #374151; font-weight: bold; }

        /* Wrapper for horizontal scroll on tables - applied via JS */
        .table-wrapper { overflow-x: auto; margin: 1em 0; -webkit-overflow-scrolling: touch; }
        .table-wrapper table { margin: 0; }

        /*
         * =======================================================================
         * MERMAID DIAGRAM EXTERNAL CSS
         * =======================================================================
         *
         * These styles apply to the container wrapping Mermaid SVGs.
         * They work in combination with the themeCSS injected in mermaid.initialize().
         *
         * WHY EXTERNAL CSS:
         * - Container styling (background, padding, scrolling) is handled here
         * - themeCSS handles internal SVG element styling
         *
         * WHY !important:
         * - Mermaid applies inline styles that need to be overridden
         * - External CSS has lower specificity than inline styles
         *
         * NOTE: If text is still invisible after themeCSS changes, inspect the
         * rendered SVG in browser DevTools to find the correct class names.
         * =======================================================================
         */
        .mermaid-placeholder { margin: 1em 0; }
        .mermaid-diagram {
            background: #1f2937;  /* Same as Mermaid's background themeVariable */
            border-radius: 0.5em;
            padding: 1em;
            overflow-x: auto;
            margin: 1em 0;
            display: flex;
            justify-content: center;
        }
        .mermaid-diagram svg { max-width: 100%; height: auto; }

        /* SVG text elements - force light text color */
        .mermaid-diagram svg text { fill: #e5e7eb !important; }
        .mermaid-diagram svg tspan { fill: #e5e7eb !important; }
        /* Mind map sections - white text on 500-shade colored backgrounds */
        .mermaid-diagram svg [class*="section-"] text,
        .mermaid-diagram svg [class*="section-"] tspan,
        .mermaid-diagram svg .mindmap-node text,
        .mermaid-diagram svg .mindmap-node tspan { fill: #ffffff !important; }
        /* Pie chart - remove opacity (now using 500 shades), white text on slices */
        .mermaid-diagram svg .pieCircle { opacity: 1 !important; }
        .mermaid-diagram svg .slice { fill: #ffffff !important; }

        /* foreignObject contains HTML <span> elements (when htmlLabels: true) */
        .mermaid-diagram svg foreignObject * { color: #e5e7eb !important; }

        /* Catch-all selectors for any label-related classes - exclude section labels */
        .mermaid-diagram svg [class*="label"]:not([class*="section-"]) { color: #e5e7eb !important; fill: #e5e7eb !important; }
        .mermaid-diagram svg [class*="Label"]:not([class*="section-"]) { color: #e5e7eb !important; fill: #e5e7eb !important; }
        .mermaid-diagram svg [class*="text"]:not([class*="section-"]) { color: #e5e7eb !important; fill: #e5e7eb !important; }
        .mermaid-diagram svg [class*="Text"]:not([class*="section-"]) { color: #e5e7eb !important; fill: #e5e7eb !important; }

        /* Packet Diagram - fix text visibility (exact Mermaid class names) */
        .mermaid-diagram svg .packetBlock { fill: #374151 !important; stroke: #6b7280 !important; }
        .mermaid-diagram svg .packetLabel { fill: #e5e7eb !important; }
        .mermaid-diagram svg .packetByte { fill: #9ca3af !important; }
        .mermaid-diagram svg .packetTitle { fill: #e5e7eb !important; }

        /* Architecture Diagram - improve border and text visibility */
        .mermaid-diagram svg .node-bkg { stroke: #9ca3af !important; stroke-width: 2px !important; }
        .mermaid-diagram svg .architecture-service text { fill: #e5e7eb !important; }
        /* Architecture labels - smaller, lighter font (prevent word-art look) */
        .mermaid-diagram svg[aria-roledescription="architecture"] text,
        .mermaid-diagram svg[aria-roledescription="architecture"] tspan {
            font-size: 14px !important;
            font-weight: 300 !important;
            font-style: normal !important;
        }

        /* ER Diagram - transparent relationship labels (cleaner look) */
        .mermaid-diagram svg .relationshipLabelBox { fill: transparent !important; stroke: none !important; }

        /* Sequence Diagram - loop/alt/opt box labels (polygon and rect) */
        .mermaid-diagram svg .loopLine { stroke: #6b7280 !important; }
        .mermaid-diagram svg .labelBox { fill: #374151 !important; stroke: #6b7280 !important; }

        /* Requirement Diagram - fix white label box */
        .mermaid-diagram svg .reqLabelBox { fill: #374151 !important; stroke: #6b7280 !important; }
        .mermaid-diagram svg rect.labelBox { fill: #374151 !important; stroke: #6b7280 !important; }

        /* Git graph - HIGHLIGHT commits (red border and exclamation mark) */
        .mermaid-diagram svg .commit-highlight-outer { fill: #374151 !important; stroke: #ef4444 !important; stroke-width: 2px !important; rx: 6 !important; ry: 6 !important; }
        .mermaid-diagram svg .commit-highlight-inner { fill: #374151 !important; stroke: none !important; }
        .mermaid-diagram svg .highlight-icon { fill: #ef4444 !important; }

        /* Sankey Diagram - make flows more visible */
        .mermaid-diagram svg .sankey-link { stroke-opacity: 0.5 !important; }
        .mermaid-diagram svg .sankey-node rect { fill: #3b82f6 !important; }

        .mermaid-loading {
            background: #374151;
            border-radius: 0.5em;
            padding: 1em;
            text-align: center;
            color: #9ca3af;
            font-size: 0.875rem;
        }
        .mermaid-loading i { margin-right: 0.5em; }
        .mermaid-error {
            background: #1f2937;
            border: 1px solid #dc2626;
            border-radius: 0.5em;
            overflow: hidden;
            margin: 1em 0;
        }
        .mermaid-error-header {
            background: rgba(220, 38, 38, 0.2);
            padding: 0.5em 1em;
            color: #fca5a5;
            font-size: 0.875rem;
        }
        .mermaid-error-header i { margin-right: 0.5em; }
        .mermaid-error-code {
            margin: 0;
            padding: 1em;
            background: #1f2937;
            overflow-x: auto;
        }
        .mermaid-error-code code {
            background: none !important;
            padding: 0 !important;
            color: #d1d5db;
            font-size: 0.8rem;
            white-space: pre-wrap;
        }

        /* File path links - clickable paths that open file preview modal */
        .file-path-link {
            color: #60a5fa;
            text-decoration: none;
            background: rgba(59, 130, 246, 0.1);
            padding: 0.1em 0.4em;
            border-radius: 0.25em;
            transition: background-color 0.15s ease;
            word-break: break-all;
        }
        .file-path-link:hover {
            background: rgba(59, 130, 246, 0.25);
            text-decoration: underline;
        }
        .file-path-link i {
            margin-right: 0.35em;
            opacity: 0.7;
        }

        /* iOS only: Android already places fixed bottom above the system nav,
           so env(safe-area-inset-bottom) there creates an empty grey strip. */
        .safe-area-bottom { padding-bottom: 0; }
        @supports (-webkit-touch-callout: none) {
            .safe-area-bottom { padding-bottom: env(safe-area-inset-bottom); }
        }

        /* Mobile: fixed layout with contained scrolling */
        @media (max-width: 767px) {
            html, body { overflow: hidden; height: 100%; }
            #messages { -webkit-overflow-scrolling: touch; }
        }

        /* Custom scrollbar for textareas - dark theme */
        textarea::-webkit-scrollbar {
            width: 6px;
        }
        textarea::-webkit-scrollbar-track {
            background: transparent;
            margin: 4px 0; /* Inset from top/bottom to respect rounded corners */
        }
        textarea::-webkit-scrollbar-thumb {
            background: #4b5563;
            border-radius: 3px;
        }
        textarea::-webkit-scrollbar-thumb:hover {
            background: #6b7280;
        }
        /* Firefox */
        textarea {
            scrollbar-width: thin;
            scrollbar-color: #4b5563 transparent;
        }

        /* Custom scrollbar for messages, conversations, and sessions - dark theme */
        #messages::-webkit-scrollbar,
        #conversations-list::-webkit-scrollbar,
        #sessions-list::-webkit-scrollbar,
        #mobile-sessions-list::-webkit-scrollbar {
            width: 6px;
        }
        #messages::-webkit-scrollbar-track,
        #conversations-list::-webkit-scrollbar-track,
        #sessions-list::-webkit-scrollbar-track,
        #mobile-sessions-list::-webkit-scrollbar-track {
            background: transparent;
        }
        #messages::-webkit-scrollbar-thumb,
        #conversations-list::-webkit-scrollbar-thumb,
        #sessions-list::-webkit-scrollbar-thumb,
        #mobile-sessions-list::-webkit-scrollbar-thumb {
            background: #4b5563;
            border-radius: 3px;
        }
        #messages::-webkit-scrollbar-thumb:hover,
        #conversations-list::-webkit-scrollbar-thumb:hover,
        #sessions-list::-webkit-scrollbar-thumb:hover,
        #mobile-sessions-list::-webkit-scrollbar-thumb:hover {
            background: #6b7280;
        }
        /* Firefox */
        #messages,
        #conversations-list,
        #sessions-list,
        #mobile-sessions-list {
            scrollbar-width: thin;
            scrollbar-color: #4b5563 transparent;
        }

        /* Custom horizontal scrollbar for screen tabs - dark theme */
        #screen-tabs::-webkit-scrollbar {
            height: 6px;
        }
        #screen-tabs::-webkit-scrollbar-track {
            background: transparent;
        }
        #screen-tabs::-webkit-scrollbar-thumb {
            background: #4b5563;
            border-radius: 3px;
        }
        #screen-tabs::-webkit-scrollbar-thumb:hover {
            background: #6b7280;
        }
        /* Firefox */
        #screen-tabs {
            scrollbar-width: thin;
            scrollbar-color: #4b5563 transparent;
        }

        /* Mobile swipe navigation */
        .swipe-active {
            /* Prevent content selection during swipe */
            user-select: none;
            -webkit-user-select: none;
        }

        /* Add subtle shadow during swipe to indicate depth */
        @media (max-width: 767px) {
            #messages,
            [x-show="isActiveScreenPanel"] {
                will-change: transform;
            }
        }
    </style>
</head>
<body class="antialiased bg-gray-900 text-gray-100 h-screen overflow-hidden" x-data="chatApp()">

    {{-- Main Layout Container --}}
    <div class="md:flex md:h-screen">

        {{-- Desktop Sidebar (hidden on mobile) --}}
        <div class="hidden md:block md:h-full">
            @include('partials.chat.sidebar')
        </div>

        {{-- Mobile Header (hidden on desktop) --}}
        <div class="md:hidden">
            @include('partials.chat.mobile-layout')
        </div>

        {{-- Main Content Area --}}
        <div class="flex-1 flex flex-col min-h-0">

            {{-- Desktop Header (hidden on mobile) - fixed at top to match fixed #messages --}}
            <div class="hidden md:flex md:fixed md:top-0 md:left-64 md:right-0 md:z-10 bg-gray-800 border-b border-gray-700 p-2 items-center justify-between">
                <div class="flex items-center gap-3 pl-2">
                    <button @click="openSessionEditModal()"
                            :disabled="!currentSession"
                            class="text-base font-semibold hover:text-blue-400 transition-colors max-w-[50ch] truncate disabled:cursor-default disabled:hover:text-white"
                            :class="{ 'cursor-pointer': currentSession }"
                            :title="currentSession ? 'Click to edit session' : ''"
                            x-text="currentSession?.name || 'New Session'">
                    </button>
                    <button @click="showAgentSelector = true"
                            class="flex items-center gap-1 text-xs text-gray-400 hover:text-gray-200 cursor-pointer"
                            aria-label="Select AI agent">
                        <span class="w-1.5 h-1.5 rounded-full shrink-0"
                              :class="{
                                  'bg-orange-500': currentAgent?.provider === 'anthropic',
                                  'bg-green-500': currentAgent?.provider === 'openai',
                                  'bg-purple-500': currentAgent?.provider === 'claude_code',
                                  'bg-rose-500': currentAgent?.provider === 'opencode',
                                  'bg-gray-500': !currentAgent
                              }"></span>
                        <span x-text="currentAgent?.name || 'Select Agent'" class="underline decoration-gray-600 hover:decoration-gray-400"></span>
                    </button>
                    {{-- Conversation status badge --}}
                    <span x-show="currentConversationUuid && currentConversationStatus"
                          class="inline-flex items-center justify-center w-4 h-4 rounded-sm cursor-help"
                          :class="getStatusColorClass(currentConversationStatus)"
                          :title="'Status: ' + currentConversationStatus">
                        {{-- Processing: SVG spinner --}}
                        <svg x-show="currentConversationStatus === 'processing'" x-cloak
                             class="animate-spin text-white" style="width: 10px; height: 10px;"
                             viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" opacity="0.25"/>
                            <path d="M12 2a10 10 0 0 1 10 10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/>
                        </svg>
                        {{-- Other statuses: FA icons --}}
                        <i x-show="currentConversationStatus !== 'processing'" class="text-white text-[10px]" :class="getStatusIconClass(currentConversationStatus)"></i>
                    </span>
                    {{-- Context window progress bar --}}
                    <x-chat.context-progress />
                </div>
                {{-- Claude usage rings + Conversation Menu (⋮) + App Tray (⊞, where the gear used to be) --}}
                <div class="relative flex items-center">
                    @include('partials.chat.claude-usage')
                    <button @click="showConversationMenu = !showConversationMenu"
                            class="text-gray-300 hover:text-white p-2 cursor-pointer"
                            title="Sessie- en chatacties">
                        <i class="fa-solid fa-ellipsis-vertical text-lg"></i>
                    </button>
                    <button @click="openAppTray()" class="text-gray-300 hover:text-white p-2 cursor-pointer" title="Apps">
                        <i class="fa-solid fa-grip text-xl"></i>
                    </button>
                    {{-- Dropdown Menu - Teleported to body to escape stacking context --}}
                    <template x-teleport="body">
                        <div x-show="showConversationMenu"
                             x-cloak
                             @click.outside="showConversationMenu = false"
                             @keydown.escape="showConversationMenu = false"
                             x-transition:enter="transition ease-out duration-100"
                             x-transition:enter-start="transform opacity-0 scale-95"
                             x-transition:enter-end="transform opacity-100 scale-100"
                             x-transition:leave="transition ease-in duration-75"
                             x-transition:leave-start="transform opacity-100 scale-100"
                             x-transition:leave-end="transform opacity-0 scale-95"
                             class="hidden md:block fixed w-48 bg-gray-700 rounded-lg shadow-lg border border-gray-600 z-[100] overflow-hidden"
                             style="top: 50px; right: 8px;">
                            {{-- Theme: Classic / Brutalism (+ Licht / Donker) --}}
                            <div class="px-4 py-2 border-b border-gray-600" @click.stop>
                                <div class="text-xs text-gray-400 mb-1">Thema</div>
                                <div class="flex gap-1">
                    <button type="button" @click="setTheme('classic')"
                            :class="theme === 'classic' ? 'bg-blue-600 text-white' : 'bg-gray-600 text-gray-200 hover:bg-gray-500'"
                            class="flex-1 text-xs py-1.5 rounded cursor-pointer">Classic</button>
                    <button type="button" @click="setTheme(theme.startsWith('brutal') ? theme : 'brutal-dark')"
                            :class="theme.startsWith('brutal') ? 'bg-blue-600 text-white' : 'bg-gray-600 text-gray-200 hover:bg-gray-500'"
                            class="flex-1 text-xs py-1.5 rounded cursor-pointer">Brutalism</button>
                    <button type="button" @click="setTheme(theme.startsWith('glass') ? theme : 'glass')"
                            :class="theme.startsWith('glass') ? 'bg-blue-600 text-white' : 'bg-gray-600 text-gray-200 hover:bg-gray-500'"
                            class="flex-1 text-xs py-1.5 rounded cursor-pointer">Glas</button>
                </div>
                <div x-show="theme.startsWith('brutal')" class="flex gap-1 mt-1">
                    <button type="button" @click="setTheme('brutal-light')"
                            :class="theme === 'brutal-light' ? 'bg-blue-600 text-white' : 'bg-gray-600 text-gray-200 hover:bg-gray-500'"
                            class="flex-1 text-xs py-1.5 rounded cursor-pointer"><i class="fa-solid fa-sun mr-1"></i>Licht</button>
                    <button type="button" @click="setTheme('brutal-dark')"
                            :class="theme === 'brutal-dark' ? 'bg-blue-600 text-white' : 'bg-gray-600 text-gray-200 hover:bg-gray-500'"
                            class="flex-1 text-xs py-1.5 rounded cursor-pointer"><i class="fa-solid fa-moon mr-1"></i>Donker</button>
                </div>
                <div x-show="theme.startsWith('glass')" class="grid grid-cols-3 gap-1 mt-1">
                    <template x-for="g in [['glass','Bordeaux'],['glass-warm','Warm'],['glass-light','Licht'],['glass-ultra','Ultra'],['glass-graphite','Grafiet']]" :key="g[0]">
                        <button type="button" @click="setTheme(g[0])"
                                :class="theme === g[0] ? 'bg-blue-600 text-white' : 'bg-gray-600 text-gray-200 hover:bg-gray-500'"
                                class="text-xs py-1.5 rounded cursor-pointer" x-text="g[1]"></button>
                    </template>
                </div>
                            </div>
                            {{-- Workspace --}}
                            <button @click="openWorkspaceSelector(); showConversationMenu = false"
                                    class="flex items-center gap-2 px-4 py-2 text-sm text-gray-200 hover:bg-gray-600 w-full text-left cursor-pointer">
                                <i class="fa-solid fa-folder w-4 text-center"></i>
                                <span class="flex-1">Workspace</span>
                                <span class="text-xs text-gray-400 truncate max-w-[80px]" x-text="currentWorkspace?.name || 'Default'"></span>
                            </button>
                            {{-- Settings --}}
                            <a href="{{ route('config.index') }}"
                               class="flex items-center gap-2 px-4 py-2 text-sm text-gray-200 hover:bg-gray-600">
                                <i class="fa-solid fa-cog w-4 text-center"></i>
                                Instellingen
                            </a>
                            {{-- Session Section Header --}}
                            <div class="px-4 py-1.5 text-xs text-gray-500 uppercase tracking-wide border-t border-gray-600">Session</div>
                            {{-- Archive/Restore Session --}}
                            <button @click="currentSession?.is_archived ? restoreSession(currentSession.id) : archiveSession(currentSession.id); showConversationMenu = false"
                                    :disabled="!currentSession"
                                    :class="!currentSession ? 'text-gray-500 cursor-not-allowed' : 'text-gray-200 hover:bg-gray-600 cursor-pointer'"
                                    class="flex items-center gap-2 px-4 py-2 text-sm w-full text-left">
                                <i class="fa-solid fa-box-archive w-4 text-center"></i>
                                <span x-text="currentSession?.is_archived ? 'Restore session' : 'Archive session'"></span>
                            </button>
                            {{-- Delete Session --}}
                            <button @click="deleteSession(currentSession?.id); showConversationMenu = false"
                                    :disabled="!currentSession"
                                    :class="!currentSession ? 'text-gray-500 cursor-not-allowed' : 'text-red-400 hover:bg-gray-600 cursor-pointer'"
                                    class="flex items-center gap-2 px-4 py-2 text-sm w-full text-left">
                                <i class="fa-solid fa-trash w-4 text-center"></i>
                                Delete session
                            </button>
                            {{-- Restore Chat (only show if session has archived conversations) --}}
                            <button x-show="hasArchivedConversations"
                                    @click="openRestoreChatModal(); showConversationMenu = false"
                                    class="flex items-center gap-2 px-4 py-2 text-sm text-gray-200 hover:bg-gray-600 cursor-pointer w-full text-left">
                                <i class="fa-solid fa-rotate-left w-4 text-center"></i>
                                Restore chat...
                            </button>
                            {{-- Conversation Section Header --}}
                            <div class="px-4 py-1.5 text-xs text-gray-500 uppercase tracking-wide border-t border-gray-600">Conversation</div>
                            {{-- Archive/Unarchive Conversation --}}
                            <button @click="toggleArchiveConversation(); showConversationMenu = false"
                                    :disabled="!currentConversationUuid"
                                    :class="!currentConversationUuid ? 'text-gray-500 cursor-not-allowed' : 'text-gray-200 hover:bg-gray-600 cursor-pointer'"
                                    class="flex items-center gap-2 px-4 py-2 text-sm w-full text-left">
                                <i class="fa-solid fa-box-archive w-4 text-center"></i>
                                <span x-text="currentConversationStatus === 'archived' ? 'Unarchive chat' : 'Archive chat'"></span>
                            </button>
                            {{-- Delete Conversation --}}
                            <button @click="deleteConversation(); showConversationMenu = false"
                                    :disabled="!currentConversationUuid"
                                    :class="!currentConversationUuid ? 'text-gray-500 cursor-not-allowed' : 'text-red-400 hover:bg-gray-600 cursor-pointer'"
                                    class="flex items-center gap-2 px-4 py-2 text-sm w-full text-left">
                                <i class="fa-solid fa-trash w-4 text-center"></i>
                                Delete chat
                            </button>
                            {{-- Version Info --}}
                            @php $__vd = app(\App\Services\VersionService::class)->getCurrentVersion(); @endphp
                            <div class="border-t border-gray-600">
                                <a href="{{ route('config.system') }}"
                                   class="flex items-center gap-2 px-4 py-2 text-xs text-gray-500 hover:text-gray-400 hover:bg-gray-600/50">
                                    <i class="fa-solid fa-tag w-4 text-center"></i>
                                    @if($__vd['mode'] === 'local')
                                        <span>{{ $__vd['branch'] ?? 'dev' }}{{ ($__vd['has_changes'] ?? false) ? '*' : '' }}</span>
                                    @else
                                        <span>{{ $__vd['tag'] ?? 'unknown' }}{{ ($__vd['build_date'] ?? null) ? ' · ' . \Carbon\Carbon::parse($__vd['build_date'])->format('M j') : '' }}</span>
                                    @endif
                                </a>
                            </div>
                        </div>
                    </template>
                </div>
            </div>

            {{-- Screen Tabs - Unified responsive tabs, fixed below header --}}
            <div class="fixed top-[57px] left-0 right-0 md:left-64 z-10">
                @include('partials.chat.screen-tabs')
            </div>

            {{-- Messages Container with Drag-and-Drop --}}
            {{-- Mobile: fixed position between header and input, contained scroll --}}
            {{-- Desktop: flex container scroll with overflow-y-auto --}}
            <div x-data="{ isDragging: false }"
                 @dragover.prevent="isDragging = true"
                 @dragleave.prevent="isDragging = false"
                 @drop.prevent="
                     isDragging = false;
                     const files = $event.dataTransfer.files;
                     for (const file of files) {
                         Alpine.store('attachments').addFile(file);
                     }
                 "
                 class="relative md:flex-1 md:flex md:flex-col md:min-h-0">

                {{-- Drop Overlay (Desktop only) - fixed position matching #messages --}}
                {{-- TODO: Extract magic numbers (108px, 110px, 57px) to computed properties.
                     These are: header (57px) + tabs height (51px desktop / 53px mobile) --}}
                <div x-cloak
                     class="fixed left-64 right-0 bg-blue-500/20 items-center justify-center z-10 pointer-events-none rounded-lg hidden"
                     :class="isDragging ? 'md:flex' : 'md:hidden'"
                     :style="{ top: currentSession ? '108px' : '57px', bottom: desktopInputHeight + 'px' }">
                    <div class="bg-gray-800 rounded-lg p-6 text-center shadow-xl border-2 border-dashed border-blue-400">
                        <i class="fa-solid fa-cloud-arrow-up text-4xl text-blue-400 mb-2"></i>
                        <p class="text-gray-200 font-medium">Drop files to attach</p>
                    </div>
                </div>

                {{-- Loading Conversation Overlay (Mobile) - visible below md breakpoint only --}}
                <div class="md:hidden">
                    <div x-cloak
                         x-show="loadingConversation"
                         x-transition:enter="transition ease-out duration-150"
                         x-transition:enter-start="opacity-0"
                         x-transition:enter-end="opacity-100"
                         x-transition:leave="transition ease-in duration-100"
                         x-transition:leave-start="opacity-100"
                         x-transition:leave-end="opacity-0"
                         class="fixed left-0 right-0 z-20 bg-gray-900/90 flex items-center justify-center backdrop-blur-sm"
                         :style="{ top: (currentSession ? '110px' : '57px'), bottom: mobileInputHeight + 'px' }">
                        <div class="flex flex-col items-center gap-3">
                            <svg class="w-8 h-8 text-gray-400 animate-spin" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                            <span class="text-gray-400 text-sm">Loading conversation...</span>
                        </div>
                    </div>
                </div>

                {{-- Loading Conversation Overlay (Desktop) - visible at md breakpoint and above only --}}
                {{-- Top offset: header (57px) + tabs (38px when visible) --}}
                <div class="hidden md:block">
                    <div x-cloak
                         x-show="loadingConversation"
                         x-transition:enter="transition ease-out duration-150"
                         x-transition:enter-start="opacity-0"
                         x-transition:enter-end="opacity-100"
                         x-transition:leave="transition ease-in duration-100"
                         x-transition:leave-start="opacity-100"
                         x-transition:leave-end="opacity-0"
                         class="fixed left-64 right-0 z-20 bg-gray-900/90 flex items-center justify-center backdrop-blur-sm"
                         :style="{ top: currentSession ? '108px' : '57px', bottom: desktopInputHeight + 'px' }">
                        <div class="flex flex-col items-center gap-3">
                            <svg class="w-8 h-8 text-gray-400 animate-spin" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                            <span class="text-gray-400 text-sm">Loading conversation...</span>
                        </div>
                    </div>
                </div>

                {{-- Messages top offset: header (57px) + tabs (38px when visible on desktop) --}}
                {{-- Only show messages container when not viewing a panel --}}
                <div x-show="!isActiveScreenPanel"
                     id="messages"
                     class="p-4 space-y-4 overflow-y-auto bg-gray-900 fixed left-0 right-0 z-0
                            md:left-64 md:pt-4 md:pb-4"
                     :class="[isDragging ? 'ring-2 ring-blue-500 ring-inset' : '', isSwiping ? 'swipe-active' : '']"
                     :style="{
                         top: (currentSession ? (windowWidth >= 768 ? '108px' : '110px') : '57px'),
                         bottom: (windowWidth >= 768 ? desktopInputHeight : mobileInputHeight) + 'px',
                         transform: isSwiping ? 'translateX(' + swipeDeltaX + 'px)' : 'translateX(0)',
                         transition: isSwiping ? 'none' : 'transform 0.3s ease-out'
                     }"
                     @scroll="handleMessagesScroll($event)"
                     @touchstart="handleSwipeStart($event)"
                     @touchmove="handleSwipeMove($event)"
                     @touchend="handleSwipeEnd($event)"
                     @touchcancel="resetSwipeState()">

                {{-- Empty State --}}
                <template x-if="messages.length === 0">
                    <div class="text-center text-gray-400 mt-10 md:mt-20">
                        <h3 class="text-xl mb-2">Welcome to PocketDev</h3>
                        <p class="text-sm md:text-base">Multi-provider AI chat with direct API streaming</p>
                    </div>
                </template>

                {{-- Load earlier turns (history is windowed for performance) --}}
                <template x-if="hasMoreMessages && messages.length > 0">
                    <div class="flex justify-center py-2">
                        <button @click="loadEarlierMessages()"
                                :disabled="loadingEarlierMessages"
                                class="text-xs px-3 py-1.5 rounded-lg bg-gray-800 hover:bg-gray-700 text-gray-300 border border-gray-700 disabled:opacity-50 cursor-pointer">
                            <span x-show="!loadingEarlierMessages">Load earlier messages</span>
                            <span x-show="loadingEarlierMessages" x-cloak>Loading…</span>
                        </button>
                    </div>
                </template>

                {{-- Messages List --}}
                <template x-for="(msg, index) in messages" :key="msg.id">
                    <div :class="msg.role === 'user' ? 'flex justify-end' : 'flex justify-start'"
                         x-bind:data-turn="Number.isInteger(msg.turn_number) ? msg.turn_number : null"
                         class="transition-colors duration-500">
                        <x-chat.user-message />
                        <x-chat.assistant-message />
                        <x-chat.thinking-block />
                        <x-chat.tool-block />
                        <x-chat.compaction-block />
                        <x-chat.system-block />
                        <x-chat.interrupted-block />
                        <x-chat.error-block />
                        <x-chat.empty-response />
                    </div>
                </template>
            </div>
            </div> {{-- End drag-and-drop wrapper --}}

            {{-- Panel Content Container --}}
            {{-- Shows rendered panel content when viewing a panel screen --}}
            <div x-show="isActiveScreenPanel"
                 x-cloak
                 class="fixed left-0 right-0 z-0 bg-gray-900 overflow-auto
                        md:left-64"
                 :class="isSwiping ? 'swipe-active' : ''"
                 :style="{
                     top: (currentSession ? (windowWidth >= 768 ? '108px' : '110px') : '57px'),
                     bottom: '0px',
                     transform: isSwiping ? 'translateX(' + swipeDeltaX + 'px)' : 'translateX(0)',
                     transition: isSwiping ? 'none' : 'transform 0.3s ease-out'
                 }"
                 @touchstart="handleSwipeStart($event)"
                 @touchmove="handleSwipeMove($event)"
                 @touchend="handleSwipeEnd($event)"
                 @touchcancel="resetSwipeState()">

                {{-- Loading State - use x-show to avoid destroying panel Alpine state --}}
                <div x-show="loadingPanel" class="absolute inset-0 flex items-center justify-center bg-gray-900/80 z-10">
                    <div class="flex flex-col items-center gap-3">
                        <svg class="w-8 h-8 text-gray-400 animate-spin" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                        </svg>
                        <span class="text-gray-400 text-sm">Loading panel...</span>
                    </div>
                </div>

                {{--
                    Panel Content (rendered HTML) - Double-buffered iframes

                    Uses two iframes (A and B) to eliminate flash when switching panels:
                    - One iframe is visible (showing current panel)
                    - The other is hidden (used for preloading next panel)
                    - On panel switch, content loads into hidden iframe, then we swap visibility

                    IMPORTANT for panel developers:
                    - x-init and init() will re-run whenever panel content is refreshed
                    - Store persistent state in panelState (synced to server) rather than local Alpine state
                    - Side effects in init() should be idempotent or guarded
                --}}
                <iframe id="panel-content-container-a"
                        x-ref="iframeA"
                        x-show="activeIframeBuffer === 'A'"
                        class="w-full h-full border-0 bg-transparent"
                        sandbox="allow-scripts allow-same-origin allow-forms allow-downloads"
                        referrerpolicy="no-referrer"
                        title="Panel content"></iframe>
                <iframe id="panel-content-container-b"
                        x-ref="iframeB"
                        x-show="activeIframeBuffer === 'B'"
                        class="w-full h-full border-0 bg-transparent"
                        sandbox="allow-scripts allow-same-origin allow-forms allow-downloads"
                        referrerpolicy="no-referrer"
                        title="Panel content"></iframe>
            </div>

            {{-- Scroll to Bottom Button (mobile) - positioned above attachment FAB --}}
            <button x-show="!isActiveScreenPanel"
                    @click="autoScrollEnabled = true; scrollToBottom()"
                    :class="(!isAtBottom && messages.length > 0) ? 'opacity-100 scale-100 pointer-events-auto' : 'opacity-0 scale-75 pointer-events-none'"
                    class="md:hidden fixed z-50 w-10 h-10 bg-gray-700 hover:bg-gray-600 text-gray-300 hover:text-white rounded-full shadow-lg flex items-center justify-center transition-all duration-200 right-4"
                    :style="{ bottom: (mobileInputHeight + 64) + 'px' }"
                    title="Scroll to bottom">
                <i class="fas fa-arrow-down"></i>
            </button>

            {{-- File Attachment FAB (mobile) - hidden when viewing panels --}}
            <template x-if="!isActiveScreenPanel">
                @include('partials.chat.attachment-fab')
            </template>

            {{-- Scroll to Bottom Button (desktop) --}}
            <button x-cloak
                    x-show="!isAtBottom && messages.length > 0 && !isActiveScreenPanel"
                    x-transition:enter="transition ease-out duration-200"
                    x-transition:enter-start="opacity-0 scale-75"
                    x-transition:enter-end="opacity-100 scale-100"
                    x-transition:leave="transition ease-in duration-150"
                    x-transition:leave-start="opacity-100 scale-100"
                    x-transition:leave-end="opacity-0 scale-75"
                    @click="autoScrollEnabled = true; scrollToBottom()"
                    class="hidden md:flex fixed z-50 w-10 h-10 bg-gray-700 hover:bg-gray-600 text-gray-300 hover:text-white rounded-full shadow-lg items-center justify-center transition-colors duration-200 cursor-pointer right-6"
                    :style="{ bottom: (desktopInputHeight + 8) + 'px' }"
                    title="Scroll to bottom">
                <i class="fas fa-arrow-down"></i>
            </button>

            {{-- Sub-agents of this session: pill above the input + sheet --}}
            @include('partials.chat.subagents')

            {{-- Desktop Input (hidden on mobile and when viewing panels) - fixed at bottom to match fixed #messages --}}
            <div x-show="!isActiveScreenPanel" x-ref="desktopInput" class="hidden md:block md:fixed md:bottom-0 md:left-64 md:right-0 md:z-10">
                @include('partials.chat.input-desktop')
            </div>
        </div>
    </div>

    {{-- Mobile Input (hidden on desktop and when viewing panels) --}}
    <div x-show="!isActiveScreenPanel" class="md:hidden">
        @include('partials.chat.input-mobile')
    </div>

    @include('partials.chat.modals')

    <script>
        // Global cache for rendered Mermaid SVGs (prevents flicker on re-render)
        // Shared between marked.js renderer and Alpine component
        window._mermaidSvgCache = new Map();

        // Global mermaid helper functions (used by both chat and file preview)
        window._escapeHtmlForMermaid = function(text) {
            if (!text) return '';
            return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        };

        window._addMermaidHighlightIcons = function(containerEl) {
            const highlights = containerEl.querySelectorAll('.commit-highlight-outer');
            highlights.forEach(rect => {
                // Skip if icon already exists (check parent for .highlight-icon)
                const parent = rect.parentNode;
                if (parent && parent.querySelector('.highlight-icon')) return;

                // Get position and size of the outer rect
                const x = parseFloat(rect.getAttribute('x')) || 0;
                const y = parseFloat(rect.getAttribute('y')) || 0;
                const width = parseFloat(rect.getAttribute('width')) || 20;
                const height = parseFloat(rect.getAttribute('height')) || 20;

                // Create exclamation mark text element
                // Position offsets (-0.5, +1.5) are visual fine-tuning for centering the "!" character
                const text = document.createElementNS('http://www.w3.org/2000/svg', 'text');
                text.setAttribute('x', x + width / 2 - 0.5);
                text.setAttribute('y', y + height / 2 + 1.5);
                text.setAttribute('text-anchor', 'middle');
                text.setAttribute('dominant-baseline', 'middle');
                text.setAttribute('font-size', '14');
                text.setAttribute('font-weight', 'bold');
                text.setAttribute('class', 'highlight-icon');
                // Use style attribute to ensure red color isn't overridden
                text.setAttribute('style', 'fill: #ef4444 !important;');
                text.textContent = '!';

                // Insert after the inner rect (so it's on top)
                const inner = parent.querySelector('.commit-highlight-inner');
                if (inner && inner.nextSibling) {
                    parent.insertBefore(text, inner.nextSibling);
                } else {
                    parent.appendChild(text);
                }
            });
        };

        // Global mermaid rendering function - used by chat messages and file preview
        // @param {HTMLElement} containerEl - Container with .mermaid-placeholder elements
        // @param {boolean} skipCache - If true, skip cache lookup and always render fresh (for file preview to avoid duplicate SVG IDs)
        window.renderMermaidDiagrams = async function(containerEl, skipCache = false) {
            if (!containerEl) return;
            // Nothing to draw: don't download Mermaid at all
            if (!containerEl.querySelector('.mermaid-placeholder:not(.mermaid-rendered):not(.mermaid-processing)')) return;
            if (typeof mermaid === 'undefined') {
                try { await window.loadMermaid(); } catch (e) { /* fall through to the code-block fallback */ }
            }
            // Fallback: if Mermaid CDN failed to load, show code blocks instead
            if (typeof mermaid === 'undefined') {
                // Allow retrying error placeholders in case Mermaid becomes available later
                const placeholders = containerEl.querySelectorAll('.mermaid-placeholder:not(.mermaid-rendered):not(.mermaid-processing)');
                for (const placeholder of placeholders) {
                    const b64 = placeholder.dataset.mermaidB64;
                    if (!b64) continue;
                    const decoded = decodeURIComponent(escape(atob(b64)));
                    placeholder.innerHTML = `<div class="mermaid-error">
                        <div class="mermaid-error-header"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Mermaid library unavailable</div>
                        <pre class="mermaid-error-code"><code>${window._escapeHtmlForMermaid(decoded)}</code></pre>
                    </div>`;
                    placeholder.classList.remove('mermaid-error'); // Clear before re-adding to reset state
                    placeholder.classList.add('mermaid-error');
                }
                return;
            }
            if (!containerEl) return;

            // Allow retrying error placeholders in case Mermaid recovered or syntax was fixed
            const placeholders = containerEl.querySelectorAll(
                '.mermaid-placeholder:not(.mermaid-rendered):not(.mermaid-processing)'
            );

            for (const placeholder of placeholders) {
                const b64 = placeholder.dataset.mermaidB64;
                const hash = placeholder.dataset.mermaidHash;
                if (!b64) continue;

                // Check global cache first - instantly restore without flicker
                // Skip cache for file preview to avoid duplicate SVG IDs when same diagram is in chat
                if (!skipCache && hash && window._mermaidSvgCache.has(hash)) {
                    placeholder.innerHTML = `<div class="mermaid-diagram">${window._mermaidSvgCache.get(hash)}</div>`;
                    window._addMermaidHighlightIcons(placeholder);
                    placeholder.classList.remove('mermaid-error');
                    placeholder.classList.add('mermaid-rendered');
                    continue;
                }

                // Decode base64 (UTF-8 safe)
                const decoded = decodeURIComponent(escape(atob(b64)));

                // Mark as processing to prevent race conditions
                placeholder.classList.add('mermaid-processing');

                try {
                    const id = 'mermaid-' + Date.now() + '-' + Math.random().toString(36).slice(2, 11);

                    // Render with timeout to prevent hanging on complex/malicious diagrams
                    const { svg } = await Promise.race([
                        mermaid.render(id, decoded),
                        new Promise((_, reject) =>
                            setTimeout(() => reject(new Error('Diagram render timeout')), 5000)
                        )
                    ]);

                    // Cache the rendered SVG in global cache for future re-renders (prevents flicker)
                    if (hash) {
                        window._mermaidSvgCache.set(hash, svg);
                    }

                    placeholder.innerHTML = `<div class="mermaid-diagram">${svg}</div>`;

                    // Add exclamation marks to HIGHLIGHT commits in gitgraph
                    window._addMermaidHighlightIcons(placeholder);

                    placeholder.classList.remove('mermaid-processing');
                    placeholder.classList.remove('mermaid-error'); // Clear error state if retrying succeeded
                    placeholder.classList.add('mermaid-rendered');
                } catch (err) {
                    console.error('Mermaid render error:', err);
                    placeholder.innerHTML = `<div class="mermaid-error">
                        <div class="mermaid-error-header"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> ${err.message === 'Diagram render timeout' ? 'Diagram render timeout' : 'Diagram syntax error'}</div>
                        <pre class="mermaid-error-code"><code>${window._escapeHtmlForMermaid(decoded)}</code></pre>
                    </div>`;
                    placeholder.classList.remove('mermaid-processing');
                    placeholder.classList.add('mermaid-error');
                }
            }

            // Final pass: add icons to ALL gitgraph diagrams (including cached ones from marked renderer)
            window._addMermaidHighlightIcons(containerEl);
        };

        // Configure marked.js with custom renderer for mermaid and syntax highlighting
        // Note: marked.js v5+ removed the highlight option, use renderer instead
        marked.use({
            renderer: {
                code(token) {
                    // token is {type, raw, text, lang, escaped} in marked v15
                    const text = token.text || '';
                    const lang = token.lang || '';

                    // Mermaid blocks: check cache first, then return placeholder for post-processing
                    if (lang === 'mermaid') {
                        // Simple hash for cache lookup (djb2 algorithm)
                        let hash = 5381;
                        for (let i = 0; i < text.length; i++) {
                            hash = ((hash << 5) + hash) + text.charCodeAt(i);
                        }
                        const hashStr = (hash >>> 0).toString(36);

                        // Check global cache - if found, output SVG directly (no flicker!)
                        if (window._mermaidSvgCache && window._mermaidSvgCache.has(hashStr)) {
                            return `<div class="mermaid-placeholder mermaid-rendered"><div class="mermaid-diagram">${window._mermaidSvgCache.get(hashStr)}</div></div>`;
                        }

                        // Not in cache - output placeholder for async rendering
                        // Use base64 encoding to safely embed the mermaid code in an attribute
                        const base64Code = btoa(unescape(encodeURIComponent(String(text))));
                        return `<div class="mermaid-placeholder" data-mermaid-b64="${base64Code}" data-mermaid-hash="${hashStr}"></div>`;
                    }

                    // Regular code: apply syntax highlighting
                    let highlighted;
                    if (lang && hljs.getLanguage(lang)) {
                        try { highlighted = hljs.highlight(String(text), { language: lang }).value; } catch (err) {}
                    }
                    if (!highlighted) {
                        try { highlighted = hljs.highlightAuto(String(text)).value; } catch (err) {
                            highlighted = String(text).replace(/</g, '&lt;').replace(/>/g, '&gt;');
                        }
                    }
                    return `<pre><code class="hljs language-${lang}">${highlighted}</code></pre>`;
                }
            }
        });

        marked.setOptions({
            breaks: true,
            gfm: true
        });

        function chatApp() {
            return {
                // State
                prompt: '',
                messages: [],
                cachedLatestActivity: null, // For sidebar polling
                sidebarPollInterval: null, // Polling interval ID
                currentConversationUuid: null,
                currentConversationStatus: null, // Current conversation status (idle, processing, archived, failed)
                showConversationMenu: false, // Dropdown menu visibility
                conversationProvider: null, // Provider of current conversation (for mid-convo agent switch)
                followUpsByConversation: {},
                sessionUiState: {},

                setFollowUpsFor(uuid, items) {
                    if (!uuid) return;
                    this.followUpsByConversation = {
                        ...this.followUpsByConversation,
                        [uuid]: Array.isArray(items) ? items : [],
                    };
                },
                get queuedFollowUps() {
                    const uuid = this.activeChatConversationUuid();
                    if (!uuid) return [];
                    return this.followUpsByConversation[uuid] || [];
                },
                set queuedFollowUps(items) {
                    const uuid = this.activeChatConversationUuid();
                    if (!uuid) return;
                    this.setFollowUpsFor(uuid, items);
                },

                // Stream state proxies (Sprint 3: delegate to _streamStore)
                get isStreaming() { return this._streamStore?.isStreaming ?? false; },
                set isStreaming(val) { if (this._streamStore) this._streamStore.isStreaming = val; },
                get canQueueFollowUp() {
                    if (!this.isStreaming || this._streamState.abortPending) return false;
                    const streamUuid = this._streamStore?._connectedUuid;
                    const activeUuid = this.activeChatConversationUuid();
                    if (!streamUuid || !activeUuid || streamUuid !== activeUuid) return false;
                    const provider = this.conversationProvider || this.provider || this.currentAgent?.provider;
                    return provider === 'cursor_agent' || provider === 'claude_code' || provider === 'opencode';
                },
                get _streamState() { return this._streamStore?._streamState ?? {}; },
                set _streamState(val) { if (this._streamStore) this._streamStore._streamState = val; },
                get _isReplaying() { return this._streamStore?._isReplaying ?? false; },
                set _isReplaying(val) { if (this._streamStore) this._streamStore._isReplaying = val; },
                get _wasStreamingBeforeHidden() { return this._streamStore?._wasStreamingBeforeHidden ?? false; },
                set _wasStreamingBeforeHidden(val) { if (this._streamStore) this._streamStore._wasStreamingBeforeHidden = val; },
                get _justCompletedStream() { return this._streamStore?._justCompletedStream ?? false; },
                set _justCompletedStream(val) { if (this._streamStore) this._streamStore._justCompletedStream = val; },
                get lastEventIndex() { return this._streamStore?.lastEventIndex ?? 0; },
                set lastEventIndex(val) { if (this._streamStore) this._streamStore.lastEventIndex = val; },
                autoScrollEnabled: true, // Auto-scroll during streaming; disabled when user scrolls up manually
                isAtBottom: true, // Track if user is at bottom of messages
                ignoreScrollEvents: false, // Ignore scroll events during conversation loading
                loadingConversation: false, // Show loading overlay during conversation loading
                _loadingConversationUuid: null, // UUID of conversation being loaded (prevents duplicate loads)
                _initDone: false, // Guard against double initialization
                sessionCost: 0,
                totalTokens: 0,

                // Sessions & Screens
                sessions: [], // All sessions for current workspace
                sessionsPage: 1, // Current page for pagination
                sessionsLastPage: 1, // Last page number
                sessionsPerPage: 20, // Sidebar page size (infinite scroll)
                loadingMoreSessions: false, // Loading state for infinite scroll
                hasMoreMessages: false, // Older turns exist beyond the loaded window
                oldestLoadedTurn: null, // Lowest turn_number currently in messages[]
                loadingEarlierMessages: false, // Loading older turns
                recentTurnsLimit: 5, // How many turns to load on open / load-earlier
                currentSession: null, // Current session object with screens
                screens: [], // Flat array of screen objects in the current session
                activeScreenId: null, // Currently active screen ID
                availablePanels: [], // Available panel tools
                _panelsFetchPending: false, // Guard against duplicate panel fetch retries
                showArchivedSessions: false, // Filter toggle
                sessionSearchQuery: '', // Filter by name
                sidebarSearchMode: 'sessions', // 'sessions' or 'conversations'
                sessionMenuId: null, // Which session's context menu is open
                sessionMenuPos: { top: 0, left: 0 }, // Position for session context menu
                workspaceHasDefaultTemplate: false, // Whether workspace has a default session template

                // Restore chat modal
                showRestoreChatModal: false, // Visibility of restore chat modal
                archivedConversations: [], // Archived conversations for current session
                loadingArchivedConversations: false, // Loading state

                // Panel content
                panelContent: '', // HTML content of active panel
                loadingPanel: false, // Loading state for panel content
                activeIframeBuffer: 'A', // Which iframe is currently visible ('A' or 'B')

                // Screen tab drag-and-drop state
                draggedScreenId: null, // ID of screen being dragged
                dragOverScreenId: null, // ID of screen being dragged over
                dragDropPosition: null, // 'before' or 'after' drop position

                // Toast notification
                toastMessage: '',
                // Claude subscription usage rings (partials/chat/claude-usage)
                claudeUsage: { five_hour: null, seven_day: null, fetched_at: null },
                // Sent user messages the server has not saved yet (the queue job saves them).
                // A reload in that window would drop them from view: { [uuid]: [{ content, at }] }
                _pendingUserMessages: {},
                showClaudeUsage: false,
                // Saved Claude Code accounts (switcher in the usage popover)
                claudeAccounts: { accounts: [], pending_login: false, busy: false, error: '' },
                claudeRings: [], // usage per saved account: [{ id, label, email, short, active, five_hour, seven_day }]
                // Theme: 'classic' | 'brutal-light' | 'brutal-dark' | 'glass[-warm|-light|-ultra|-graphite]' (per device, see partials/pwa-head)
                theme: window.pdCurrentTheme ? window.pdCurrentTheme() : 'classic',
                // App Tray (link tiles added by agents via `pd app-tray`)
                showAppTray: false,
                appTrayItems: [],
                appTrayLoading: false,
                appTraySelected: null, // app whose sub-links are shown
                appTrayTodo: { open: 0, urgent: 0 }, // built-in Todo tile badge
                // Todo app (modal has its own Alpine scope, see partials/chat/modals/todos)
                showTodos: false,
                // Sub-agents of the current session (pill + sheet above the input)
                subagents: { running: 0, items: [] },
                showSubagentSheet: false,
                subagentOpen: {},      // task id -> expanded steps
                subagentFlash: false,  // briefly show "Sub-agent klaar"
                _subagentTimer: null,
                _subagentFetchedAt: 0,
                _subagentSessionId: null,
                _subagentTick: 0,
                // Full-history viewer of one sub-agent (partials/chat/subagent-viewer)
                subagentViewer: { open: false, taskId: null, title: '', agent: '', status: '', streaming: false,
                                  duration: 0, items: [], cursor: 0, loading: false, stick: true, _fetchedAt: 0 },
                _subagentViewerTimer: null,
                _svBlocks: {},
                _svTools: {},
                _svSeq: 0,
                // Running sub-agents per session / chat tab (badges in sidebar + tab bar)
                runningSubagents: { sessions: {}, conversations: {} },
                // Claude Code Remote Control for the current chat (see RemoteControlService)
                remoteControl: { enabled: false, running: false, paused: false, connected: false, url: null, name: null, error: null, imported_at: null, busy: false },
                _remoteControlUuid: null,
                _remoteControlPoll: null,
                toastVisible: false,

                // Mobile swipe navigation
                swipeStartX: 0,
                swipeStartY: 0,
                swipeCurrentX: 0,
                swipeDeltaX: 0,
                isSwiping: false,
                swipeThreshold: 80, // Minimum distance to trigger screen change
                swipeEdgeResistance: 0.3, // How much movement at edges (30%)

                // Computed: filtered sessions based on search query
                get filteredSessions() {
                    // Return all sessions if no search query
                    if (!this.sessionSearchQuery) return this.sessions;
                    const query = this.sessionSearchQuery.toLowerCase();
                    return this.sessions.filter(s =>
                        (s.name || '').toLowerCase().includes(query)
                    );
                },

                // Computed: panels grouped by category for dropdown display
                // Categories are sorted alphabetically, with 'other' always last
                get panelsByCategory() {
                    const groups = {};

                    this.availablePanels.forEach(panel => {
                        const cat = panel.category || 'other';
                        if (!groups[cat]) groups[cat] = { category: cat, panels: [] };
                        groups[cat].panels.push(panel);
                    });

                    return Object.values(groups).sort((a, b) => {
                        // 'other' always goes last
                        if (a.category === 'other' && b.category !== 'other') return 1;
                        if (b.category === 'other' && a.category !== 'other') return -1;
                        // Otherwise alphabetical
                        return a.category.localeCompare(b.category);
                    });
                },

                // Computed: visible screen order (excludes screens with archived conversations)
                get visibleScreenOrder() {
                    let order = this.currentSession?.screen_order;
                    // Nested create payloads can ship screen_order as a JSON string
                    if (typeof order === 'string') {
                        try { order = JSON.parse(order); } catch { order = []; }
                    }
                    const isVisible = (screen) => {
                        if (!screen) return false;
                        if (screen.type === 'panel') return true;
                        return screen.conversation?.status !== 'archived';
                    };
                    if (!Array.isArray(order) || order.length === 0) {
                        return (this.screens || []).filter(isVisible).map(s => s.id);
                    }
                    return order.filter(screenId => {
                        const screen = this._screenMap?.[screenId] || this.screens.find(s => s.id === screenId);
                        return isVisible(screen);
                    });
                },

                // Computed: get the active screen object
                get activeScreen() {
                    if (!this.activeScreenId) return null;
                    return this._screenMap?.[this.activeScreenId] || this.screens.find(s => s.id === this.activeScreenId);
                },

                // Computed: is the active screen a panel?
                get isActiveScreenPanel() {
                    return this.activeScreen?.type === 'panel';
                },

                // Agents
                agents: [],
                currentAgentId: null,

                // Skills autocomplete
                skills: [],
                skillSuggestions: [],
                showSkillSuggestions: false,
                selectedSkillIndex: 0,
                activeSkill: null, // Currently selected skill (shown as chip above textarea)

                // Provider/Model - Dual architecture: agent-based (new) + direct provider/model (legacy)
                // This supports backwards compatibility while transitioning to full agent-based system
                provider: 'anthropic',
                model: 'claude-sonnet-4-5-20250929',
                providers: {},
                availableModels: {},

                // Provider-specific reasoning settings
                anthropicThinkingBudget: 0,
                openaiReasoningEffort: 'none',
                openaiCompatibleReasoningEffort: 'none',
                claudeCodeThinkingTokens: 0,
                claudeCodeAllowedTools: [], // Empty = all tools allowed

                // Response length modes
                responseLevel: 1,
                responseLevels: [], // Loaded from API

                // Modals
                showMobileDrawer: false,
                showShortcutsModal: false,
                showAgentSelector: false,
                showWorkspaceSelector: false,
                showPricingSettings: false,
                showMessageDetails: false,
                showOpenAiModal: false,
                showClaudeCodeAuthModal: false,
                showErrorModal: false,
                showSearchModal: false,
                showRenameModal: false,
                showSystemPromptPreview: false,

                // Conversation title (rename)
                currentConversationTitle: null,
                renameTitle: '',
                renameTabLabel: '',
                renameSaving: false,

                // Session edit modal (combined session name + chat labels)
                showSessionEditModal: false,
                sessionEditName: '',
                sessionEditChats: [],  // Array of {screenId, chatNumber, label}
                sessionEditSaving: false,

                _systemPromptPreviewNonce: 0,
                systemPromptPreview: {
                    loading: false,
                    error: null,
                    agentName: '',
                    sections: [],
                    totalTokens: 0,
                    expandedSections: {},
                    rawViewSections: {},
                    copied: false,
                },
                errorMessage: '',
                openAiKeyInput: '',

                // Workspace state
                workspaces: [],
                workspacesLoading: false,
                currentWorkspace: null,
                currentWorkspaceId: null,
                _workspaceSwitchVersion: 0,        // Guards against stale async operations on rapid switch
                _lastSessionIdFromWorkspace: null, // Last session ID returned from workspace API (for init)

                // Conversation search
                showSearchInput: false,

                // Copy message state
                copiedMessageId: null,
                conversationSearchQuery: '',
                conversationSearchResults: [],
                conversationSearchLoading: false,
                conversationSearchRequestId: 0, // For ignoring stale search responses
                showArchivedConversations: false, // Filter to include archived conversations
                pendingScrollToTurn: null, // Set when loading from search result

                // Pricing settings (per-model) - loaded from API via fetchPricing()
                modelPricing: {},
                pricingProvider: 'anthropic',
                pricingModel: 'claude-sonnet-4-5-20250929',
                // Legacy flat values (used as fallback)
                defaultPricing: { input: 3.00, output: 15.00, cacheWrite: 3.75, cacheRead: 0.30 },

                // Token tracking (for cost breakdown)
                inputTokens: 0,
                outputTokens: 0,
                cacheCreationTokens: 0,
                cacheReadTokens: 0,

                // Context window tracking
                contextWindowSize: 0,
                lastContextTokens: 0,
                contextPercentage: 0,
                contextWarningLevel: 'safe',

                // Per-message breakdown
                breakdownMessage: null,

                // Copy conversation state
                copyingConversation: false,

                // Voice recording state
                isRecording: false,
                isProcessing: false,
                mediaRecorder: null,
                audioChunks: [],
                openAiKeyConfigured: false,
                autoSendAfterTranscription: false,
                // File upload mode: true = record full audio then transcribe (better for pauses)
                // false = realtime streaming (live transcription)
                useFileUploadTranscription: true,

                // Realtime transcription state (WebSocket-based, used when useFileUploadTranscription=false)
                realtimeWs: null,
                realtimeTranscript: '',
                realtimeAudioContext: null,
                realtimeAudioWorklet: null,
                realtimeStream: null,
                waitingForFinalTranscript: false,
                stopTimeout: null,
                currentTranscriptItemId: null,

                // Input height tracking (for dynamic messages container bottom)
                mobileInputHeight: 57,
                desktopInputHeight: 65,
                windowWidth: window.innerWidth,

                // Anthropic API key state (for Claude Code)
                anthropicKeyInput: '',
                anthropicKeyConfigured: false,

                // === Store References (Sprint 3: Frontend Extraction) ===
                _messageStore: null,
                _streamStore: null,

                async init() {
                    // Guard against double initialization
                    if (this._initDone) {
                        this.debugLog('init() SKIPPED (already done)');
                        return;
                    }
                    this._initDone = true;
                    this.debugLog('init() started');

                    // Track input heights for dynamic messages container positioning.
                    // Must run before the awaits below: on a chat that is streaming, init()
                    // waits on the live stream and never got here (input could cover messages).
                    this.$nextTick(() => {
                        if (this.$refs.mobileInput) {
                            const resizeObserver = new ResizeObserver((entries) => {
                                for (const entry of entries) {
                                    // Add 1px for border-top on input container
                                    this.mobileInputHeight = entry.contentRect.height + 1;
                                }
                            });
                            resizeObserver.observe(this.$refs.mobileInput);
                        }

                        if (this.$refs.desktopInput) {
                            const desktopResizeObserver = new ResizeObserver((entries) => {
                                for (const entry of entries) {
                                    // Add 1px for border-top on input container
                                    this.desktopInputHeight = entry.contentRect.height + 1;
                                }
                            });
                            desktopResizeObserver.observe(this.$refs.desktopInput);
                        }
                    });


                    try {
                        const raw = sessionStorage.getItem('pocketdev_session_ui');
                        if (raw) {
                            const parsed = JSON.parse(raw);
                            if (parsed && typeof parsed === 'object') {
                                this.sessionUiState = parsed;
                            }
                        }
                    } catch (e) {
                        this.sessionUiState = {};
                    }

                    // === Initialize Stores (Sprint 3: Frontend Extraction) ===
                    const self = this;

                    // Create message store
                    this._messageStore = window.createMessageStore({
                        getCurrentModel: () => this.model,
                        getCurrentAgent: () => this.currentAgent,
                    });
                    // Sync messages array reference for Blade template compatibility
                    this.messages = this._messageStore.messages;

                    // Create stream store with callbacks
                    this._streamStore = window.createStreamStore({
                        getConversationUuid: () => this.currentConversationUuid,
                        getMessages: () => this.messages,
                        messageStore: this._messageStore,
                        scrollToBottom: () => this.scrollToBottom(),
                        refreshSessionScreens: () => this.refreshSessionScreens(),
                        dispatch: (event) => this.$dispatch(event),
                        showError: (msg) => this.showError(msg),
                        debugLog: (msg, data) => this.debugLog(msg, data),
                        onStreamEvent: (event) => this.handleStreamEvent(event),
                        onStreamStart: () => {
                            const uuid = this._streamStore?._connectedUuid;
                            if (!uuid || uuid === this.currentConversationUuid) {
                                this.currentConversationStatus = 'processing';
                            }
                        },
                        onStreamEnd: (status) => {
                            const uuid = this._streamStore?._connectedUuid;
                            if (!uuid || uuid === this.currentConversationUuid) {
                                this.currentConversationStatus = status === 'failed' ? 'failed' : 'idle';
                            }
                            if (uuid) {
                                this.syncFollowUpsFromServer(uuid);
                            }
                        },
                        onAbortCleanup: (state) => {
                            // Clean up in-progress streaming messages on abort
                            const incompleteThinkingIndices = [];
                            for (const blockIdx in state.thinkingBlocks) {
                                const block = state.thinkingBlocks[blockIdx];
                                if (block && !block.complete && block.msgIndex >= 0 && block.msgIndex < this.messages.length) {
                                    incompleteThinkingIndices.push(block.msgIndex);
                                }
                            }
                            incompleteThinkingIndices.sort((a, b) => b - a);
                            for (const idx of incompleteThinkingIndices) {
                                this.messages.splice(idx, 1);
                                if (state.textMsgIndex > idx) state.textMsgIndex--;
                                if (state.toolMsgIndex > idx) state.toolMsgIndex--;
                            }
                            // Remove empty text blocks
                            if (state.textMsgIndex >= 0 && state.textMsgIndex < this.messages.length) {
                                const textMsg = this.messages[state.textMsgIndex];
                                if (!textMsg.content || textMsg.content.trim() === '') {
                                    this.messages.splice(state.textMsgIndex, 1);
                                }
                            }
                            // Mark any in-progress tool blocks as interrupted
                            // so the amber/warning styling shows immediately (matches DB-loaded view)
                            for (const msg of this.messages) {
                                if (msg.role === 'tool' && state.waitingForToolResults.has(msg.toolId)) {
                                    msg.toolInterrupted = true;
                                    msg.collapsed = false; // Show expanded so user sees what was attempted
                                    // Set toolPartialInput for tools still mid-streaming (before tool_use_stop)
                                    // so they render via Case 2 (pre with wrapping) matching the DB-loaded view.
                                    // Only when toolInProgress — tools that completed tool_use_stop have valid
                                    // JSON in toolInput and should keep using formatToolContent (Case 3).
                                    if (state.toolInProgress && msg.toolInput && typeof msg.toolInput === 'string') {
                                        msg.toolPartialInput = msg.toolInput;
                                    }
                                }
                            }
                            // Add interrupted marker
                            this.messages.push({
                                id: 'msg-' + Date.now() + '-interrupted',
                                role: 'interrupted',
                                content: 'Response interrupted',
                                timestamp: new Date().toISOString(),
                            });
                            this.scrollToBottom();
                        },
                        setQueuedFollowUps: (items, uuid) => {
                            this.setFollowUpsFor(
                                uuid || this._streamStore?._connectedUuid || this.currentConversationUuid,
                                items
                            );
                        },
                        getModel: () => this.model,
                        getCurrentAgent: () => this.currentAgent,
                        updateContext: (data) => {
                            if (data.contextWindowSize !== undefined && data.contextWindowSize > 0) {
                                this.contextWindowSize = data.contextWindowSize;
                            }
                            if (data.contextPercentage !== undefined) {
                                this.contextPercentage = data.contextPercentage;
                                this.lastContextTokens = data.lastContextTokens || 0;
                                this.updateContextWarningLevel();
                            }
                        },
                        showClaudeCodeAuthModal: () => {
                            this.showClaudeCodeAuthModal = true;
                        },
                    });

                    // Fetch pricing from database
                    await this.fetchPricing();

                    // Fetch providers
                    await this.fetchProviders();

                    // Fetch workspaces and active workspace (must happen before agents/conversations)
                    await this.fetchWorkspaces();
                    await this.fetchActiveWorkspace();

                    // Fetch available agents (filtered by workspace)
                    await this.fetchAgents();

                    // Fetch available panels for the "Add Panel" menu
                    await this.fetchAvailablePanels();

                    // Restore filter states from sessionStorage
                    const savedArchiveFilter = sessionStorage.getItem('pocketdev_showArchivedSessions');
                    if (savedArchiveFilter === 'true') {
                        this.showArchivedSessions = true;
                        this.showSearchInput = true;
                    }
                    const savedSearchMode = sessionStorage.getItem('pocketdev_sidebarSearchMode');
                    if (savedSearchMode === 'conversations') {
                        this.sidebarSearchMode = 'conversations';
                        this.showSearchInput = true;
                    }
                    const savedArchivedConversations = sessionStorage.getItem('pocketdev_showArchivedConversations');
                    if (savedArchivedConversations === 'true') {
                        this.showArchivedConversations = true;
                    }

                    // Load sessions list
                    await this.fetchSessions();

                    // Watch for filter changes to persist to sessionStorage
                    this.$watch('showArchivedSessions', (value) => {
                        if (value) {
                            sessionStorage.setItem('pocketdev_showArchivedSessions', 'true');
                        } else {
                            sessionStorage.removeItem('pocketdev_showArchivedSessions');
                        }
                    });
                    this.$watch('sidebarSearchMode', (value) => {
                        if (value === 'conversations') {
                            sessionStorage.setItem('pocketdev_sidebarSearchMode', 'conversations');
                        } else {
                            sessionStorage.removeItem('pocketdev_sidebarSearchMode');
                        }
                    });
                    this.$watch('showArchivedConversations', (value) => {
                        if (value) {
                            sessionStorage.setItem('pocketdev_showArchivedConversations', 'true');
                        } else {
                            sessionStorage.removeItem('pocketdev_showArchivedConversations');
                        }
                    });

                    // Sync active conversation status to screen data and sidebar session data
                    // Remote Control state follows the open chat
                    // (provider/screen can settle after the uuid, so watch those too)
                    this.$watch('currentConversationUuid', () => this.refreshRemoteControl());
                    // Sub-agents follow the open session (currentSession is replaced often, compare ids)
                    this.$watch('currentSession', (session) => {
                        if ((session?.id || null) !== this._subagentSessionId) this.refreshSubagents();
                    });
                    setInterval(() => { if (this.subagents.running > 0) this._subagentTick++; }, 1000);
                    this.refreshSubagents();
                    this.refreshRunningSubagents();
                    this.refreshClaudeUsage();
                    this.loadClaudeAccounts();
                    this.$watch('conversationProvider', () => this.refreshRemoteControl());
                    this.$watch('activeScreenId', () => this.refreshRemoteControl());

                    this.$watch('currentConversationStatus', (newStatus) => {
                        if (!newStatus) return;

                        // (a) Sync to active screen's conversation (for tab icon)
                        const activeScreen = this.getScreen(this.activeScreenId);
                        if (
                            !activeScreen ||
                            activeScreen.type !== 'chat' ||
                            activeScreen.conversation?.uuid !== this.currentConversationUuid
                        ) {
                            return;
                        }
                        activeScreen.conversation.status = newStatus;

                        // (b) Sync to session in this.sessions (for sidebar icon)
                        if (this.currentSession?.id) {
                            const sessionIdx = this.sessions.findIndex(s => s.id === this.currentSession.id);
                            if (sessionIdx !== -1) {
                                const sidebarSession = this.sessions[sessionIdx];
                                const screenInSidebar = sidebarSession.screens?.find(
                                    sc => sc.conversation?.id === activeScreen?.conversation_id
                                );
                                if (screenInSidebar?.conversation) {
                                    screenInSidebar.conversation.status = newStatus;
                                    screenInSidebar.conversation.last_activity_at = new Date().toISOString();
                                }
                            }
                        }
                    });

                    // Start polling for sidebar updates
                    this.startSidebarPolling();

                    // Check OpenAI key for voice transcription
                    await this.checkOpenAiKey();

                    // Check Anthropic key for Claude Code
                    await this.checkAnthropicKey();

                    // Check if returning from settings
                    const returningFromSettings = localStorage.getItem('pocketdev_returning_from_settings');
                    if (returningFromSettings) {
                        localStorage.removeItem('pocketdev_returning_from_settings');
                    }

                    // Check URL for session ID and load if present
                    const urlSessionId = this.getSessionIdFromUrl();
                    if (urlSessionId) {
                        // Ensure history state is set on page load/refresh
                        // (browsers don't persist history.state across refreshes)
                        if (!history.state?.sessionId) {
                            history.replaceState({ sessionId: urlSessionId }, '', location.href);
                        }

                        await this.loadSession(urlSessionId);

                        // Trigger initial mermaid rendering after session load
                        setTimeout(() => {
                            this.$nextTick(() => {
                                const container = document.getElementById('messages');
                                if (container) this.renderMermaidDiagrams(container);
                            });
                        }, 500);

                        // Scroll to bottom if returning from settings
                        if (returningFromSettings) {
                            this.$nextTick(() => this.scrollToBottom());
                        }
                    } else if (this._lastSessionIdFromWorkspace) {
                        // No URL session, but workspace has a last active session - restore it
                        // Note: Session may not be in first page if it has old updated_at but is still "last active"
                        let lastSession = this.sessions.find(s => s.id === this._lastSessionIdFromWorkspace);
                        if (!lastSession) {
                            // Fallback: fetch by ID (session may be past page 1 due to old updated_at)
                            try {
                                const resp = await fetch(`/api/sessions/${this._lastSessionIdFromWorkspace}`);
                                if (resp.ok) {
                                    lastSession = await resp.json();
                                    this.sessions.unshift(lastSession); // Keep sidebar consistent
                                }
                            } catch (_) {}
                        }
                        if (lastSession && !lastSession.is_archived) {
                            this.debugLog('Restoring last session from workspace', { sessionId: this._lastSessionIdFromWorkspace });
                            await this.loadSession(this._lastSessionIdFromWorkspace, { replaceUrl: true });
                        } else {
                            // Session was deleted or archived - stay on home page
                            if (!history.state) {
                                history.replaceState({ home: true }, '', location.href);
                            }
                        }
                    } else {
                        // On home page, ensure we have a known state (not null)
                        if (!history.state) {
                            history.replaceState({ home: true }, '', location.href);
                        }
                    }

                    // Handle browser back/forward navigation
                    window.addEventListener('popstate', (event) => {
                        // Ignore filePreview history states (handled by filePreview store)
                        if (event.state?.filePreview) {
                            return;
                        }

                        // If modals are open OR were just closed by back button, don't navigate
                        const modalStore = Alpine.store('modalBackButton');
                        if (modalStore && (modalStore.count > 0 || modalStore._handledBackNavigation)) {
                            // Reset the flag for next time
                            modalStore._handledBackNavigation = false;
                            return;
                        }

                        if (event.state && event.state.sessionId) {
                            // Don't reload if we're already on this session
                            if (this.currentSession?.id === event.state.sessionId) {
                                return;
                            }
                            this.loadSession(event.state.sessionId);
                        } else {
                            // Back to home state - clear session
                            this.currentSession = null;
                            this.screens = [];
                            this.activeScreenId = null;
                            if (this._messageStore) this._messageStore.clearMessages();
                            this.currentConversationUuid = null;
                        }
                    });

                    // Track window resize for responsive layout calculations
                    window.addEventListener('resize', () => {
                        this.windowWidth = window.innerWidth;
                    });

                    // Initialize panel iframe swipe listener for mobile tab switching
                    this.initPanelSwipeListener();

                    // Pick up turns that start server-side while this chat sits idle, e.g. a
                    // PocketDev sub-agent that finished and woke this conversation up with a
                    // <subagent-notification>. Requires two consecutive sightings so it never
                    // races with a message the user is sending right now.
                    let idleStreamSeen = { uuid: null, count: 0 };
                    setInterval(async () => {
                        const uuid = this.currentConversationUuid;
                        if (!uuid || document.hidden || this.isStreaming || this.loadingConversation) {
                            idleStreamSeen = { uuid: null, count: 0 };
                            return;
                        }
                        try {
                            const res = await fetch(`/api/conversations/${uuid}/stream-status`);
                            if (!res.ok) return;
                            const data = await res.json();
                            if (!data.is_streaming || this.currentConversationUuid !== uuid || this.isStreaming) {
                                idleStreamSeen = { uuid: null, count: 0 };
                                return;
                            }
                            idleStreamSeen = {
                                uuid,
                                count: idleStreamSeen.uuid === uuid ? idleStreamSeen.count + 1 : 1,
                            };
                            if (idleStreamSeen.count >= 2 && !this.loadingConversation) {
                                idleStreamSeen = { uuid: null, count: 0 };
                                await this.loadConversationForScreen(uuid);
                            }
                        } catch (e) {
                            // Offline or transient error: try again on the next tick
                        }
                    }, 4000);

                    // Handle visibility changes (phone standby, tab switching)
                    // Refresh session screens when page becomes visible again
                    document.addEventListener('visibilitychange', async () => {
                        if (document.hidden) {
                            // Track whether we were streaming when tab went to background
                            this._wasStreamingBeforeHidden = this.isStreaming;
                        } else {
                            // Reconnect stream FIRST if actively streaming.
                            // IMPORTANT: Do this BEFORE refreshSessionScreens() to prevent
                            // the screen refresh from killing a just-established stream connection
                            // (Issue #163: refreshSessionScreens can change activeScreenId which
                            // triggers disconnectFromStream via watchers).
                            if (this.currentConversationUuid && (this.isStreaming || this._wasStreamingBeforeHidden)) {
                                await this.checkAndReconnectStream(this.currentConversationUuid);
                            }

                            // Clear the flag after reconnection attempt
                            this._wasStreamingBeforeHidden = false;

                            // Only refresh screens if NOT actively streaming.
                            // During streaming, screen changes could race with the stream connection.
                            if (this.currentSession?.id && !this.isStreaming) {
                                setTimeout(() => {
                                    this.refreshSessionScreens();
                                }, 500);
                            }
                        }
                    });

                    // Event delegation for file path links (using data attributes instead of onclick)
                    document.addEventListener('click', (e) => {
                        const link = e.target.closest('.file-path-link');
                        if (link) {
                            e.preventDefault();
                            const filePath = link.dataset.filePath;
                            if (filePath) {
                                try {
                                    const store = Alpine.store('filePreview');
                                    if (store) {
                                        store.open(filePath);
                                    }
                                } catch (err) {
                                    console.error('filePreview error:', err);
                                }
                            }
                        }
                    });

                    // Trigger mermaid diagram rendering after message updates (debounced for streaming)
                    this.$watch('messages', () => {
                        clearTimeout(this._mermaidTimeout);
                        this._mermaidTimeout = setTimeout(() => {
                            this.$nextTick(() => {
                                const container = document.getElementById('messages');
                                if (container) {
                                    this.renderMermaidDiagrams(container);
                                }
                            });
                        }, 300);
                    }, { deep: true });
                },

                // Extract session ID from URL path (strict UUID validation)
                getSessionIdFromUrl() {
                    const path = window.location.pathname.replace(/\/+$/, ''); // tolerate trailing slash
                    const match = path.match(/^\/session\/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i);
                    return match ? match[1] : null;
                },

                // Update URL to reflect current session
                // Use replace: true to avoid back-button loops when clearing invalid URLs
                updateSessionUrl(sessionId = null, { replace = false } = {}) {
                    const newPath = sessionId ? `/session/${sessionId}` : '/';
                    const state = sessionId ? { sessionId } : {};

                    // Only update if path actually changed
                    if (window.location.pathname !== newPath) {
                        if (replace) {
                            window.history.replaceState(state, '', newPath);
                        } else {
                            window.history.pushState(state, '', newPath);
                        }
                    }
                },

                async fetchProviders() {
                    try {
                        const response = await fetch('/api/providers');
                        const data = await response.json();
                        this.providers = data.providers;

                        // Find available providers
                        const availableProviders = Object.entries(data.providers)
                            .filter(([key, p]) => p.available)
                            .map(([key]) => key);

                        // Select default provider, falling back to first available
                        const defaultProvider = data.default || 'anthropic';
                        if (availableProviders.includes(defaultProvider)) {
                            this.provider = defaultProvider;
                        } else if (availableProviders.length > 0) {
                            this.provider = availableProviders[0];
                        } else {
                            this.provider = defaultProvider; // Keep default even if unavailable
                        }

                        // Store response levels from API
                        if (data.response_levels) {
                            this.responseLevels = Object.values(data.response_levels);
                        }
                        this.updateModels();
                    } catch (err) {
                        console.error('Failed to fetch providers:', err);
                        this.showError('Failed to load providers');
                    }
                },

                async fetchAgents() {
                    try {
                        let url = '/api/agents';
                        if (this.currentWorkspaceId) {
                            url += '?workspace_id=' + this.currentWorkspaceId;
                        }
                        const response = await fetch(url);
                        const data = await response.json();
                        this.agents = data.data || [];

                        // Check if current agent still exists in fetched agents
                        const currentAgentExists = this.currentAgentId && this.agents.some(a => a.id === this.currentAgentId);

                        // If current agent doesn't exist in this workspace
                        if (this.currentAgentId && !currentAgentExists) {
                            if (this.agents.length > 0) {
                                // Auto-select default agent or first available
                                const defaultAgent = this.agents.find(a => a.is_default) || this.agents[0];
                                await this.selectAgent(defaultAgent, false, { syncBackend: false });
                            } else {
                                // No agents in this workspace - clear selection
                                this.currentAgentId = null;
                                this.claudeCodeAllowedTools = [];
                            }
                        } else if (!this.currentAgentId && this.agents.length > 0) {
                            // No agent selected but agents available - auto-select
                            const defaultAgent = this.agents.find(a => a.is_default) || this.agents[0];
                            await this.selectAgent(defaultAgent, false, { syncBackend: false });
                        }
                    } catch (err) {
                        console.error('Failed to fetch agents:', err);
                    }
                },

                async fetchSkills() {
                    if (!this.currentAgentId) {
                        this.skills = [];
                        return;
                    }
                    // Capture agent ID to detect stale responses
                    const agentId = this.currentAgentId;
                    try {
                        const response = await fetch(`/api/agents/${agentId}/skills`);
                        const data = await response.json();
                        // Ignore stale response if agent changed during fetch
                        if (this.currentAgentId !== agentId) return;
                        this.skills = data.skills || [];
                    } catch (err) {
                        console.error('Failed to fetch skills:', err);
                        // Only clear skills if still on same agent
                        if (this.currentAgentId === agentId) {
                            this.skills = [];
                        }
                    }
                },

                updateSkillSuggestions() {
                    // Don't show suggestions if a skill is already active
                    if (this.activeSkill) {
                        this.showSkillSuggestions = false;
                        this.skillSuggestions = [];
                        return;
                    }

                    if (!this.prompt.startsWith('/')) {
                        this.showSkillSuggestions = false;
                        this.skillSuggestions = [];
                        return;
                    }

                    const query = this.prompt.slice(1).toLowerCase();

                    // Built-in commands for Claude Code — shown in autocomplete but sent
                    // directly as /command rather than activating the skill system.
                    const activeProvider = this.conversationProvider || this.provider;
                    const builtInDefs = activeProvider === 'claude_code' ? [
                        { name: 'compact', when_to_use: 'Compact conversation to reduce context usage', isBuiltin: true },
                    ] : [];
                    const builtInSuggestions = builtInDefs.filter(cmd =>
                        cmd.name.includes(query) || cmd.when_to_use.toLowerCase().includes(query)
                    );

                    // Filter skills matching the query (guard against null when_to_use)
                    const skillSuggestions = this.skills.filter(skill => {
                        const name = (skill.name || '').toLowerCase();
                        const whenToUse = (skill.when_to_use || '').toLowerCase();
                        return name.includes(query) || whenToUse.includes(query);
                    });

                    this.skillSuggestions = [...builtInSuggestions, ...skillSuggestions].slice(0, 8);
                    this.showSkillSuggestions = this.skillSuggestions.length > 0;
                    this.selectedSkillIndex = 0;
                },

                selectSkill(skill) {
                    // Built-in commands (e.g. /compact) are sent directly as /command text
                    // rather than activating the skill system with instruction prepending.
                    if (skill.isBuiltin) {
                        this.prompt = '/' + skill.name;
                        this.showSkillSuggestions = false;
                        this.$nextTick(() => {
                            this.$refs.promptInput?.focus();
                        });
                        return;
                    }

                    // Set active skill and clear prompt (skill shown as chip above textarea)
                    this.activeSkill = skill;
                    this.prompt = '';
                    this.showSkillSuggestions = false;
                    this.$nextTick(() => {
                        this.$refs.promptInput?.focus();
                    });
                },

                clearActiveSkill() {
                    this.activeSkill = null;
                },

                findSkillByName(name) {
                    return this.skills.find(s => s.name.toLowerCase() === name.toLowerCase());
                },

                handleSkillKeydown(event) {
                    // Handle backspace on empty textarea to restore skill to prompt
                    if (event.key === 'Backspace' && this.activeSkill && this.prompt === '') {
                        event.preventDefault();
                        // Restore skill name to prompt (minus last char for natural backspace feel)
                        const skillName = '/' + this.activeSkill.name;
                        this.prompt = skillName.slice(0, -1);
                        this.activeSkill = null;
                        return;
                    }

                    // Handle space to activate skill when typing /command directly
                    if (event.key === ' ' && this.prompt.startsWith('/') && !this.activeSkill) {
                        const skillName = this.prompt.slice(1).trim();
                        const skill = this.findSkillByName(skillName);
                        if (skill) {
                            event.preventDefault();
                            this.selectSkill(skill);
                            return;
                        }
                    }

                    if (!this.showSkillSuggestions) return;

                    if (event.key === 'ArrowDown') {
                        event.preventDefault();
                        this.selectedSkillIndex = Math.min(this.selectedSkillIndex + 1, this.skillSuggestions.length - 1);
                    } else if (event.key === 'ArrowUp') {
                        event.preventDefault();
                        this.selectedSkillIndex = Math.max(this.selectedSkillIndex - 1, 0);
                    } else if (event.key === 'Tab' || event.key === 'Enter') {
                        if (this.skillSuggestions.length > 0) {
                            event.preventDefault();
                            this.selectSkill(this.skillSuggestions[this.selectedSkillIndex]);
                        }
                    } else if (event.key === 'Escape') {
                        this.showSkillSuggestions = false;
                    }
                },

                // Agent helper methods
                get currentAgent() {
                    return this.agents.find(a => a.id === this.currentAgentId);
                },

                get availableAgents() {
                    return this.agents;
                },

                get availableProviderKeys() {
                    const providers = new Set(this.availableAgents.map(a => a.provider));
                    return ['anthropic', 'openai', 'claude_code', 'codex', 'cursor_agent', 'opencode', 'openai_compatible'].filter(p => providers.has(p));
                },

                agentsForProvider(providerKey) {
                    return this.availableAgents.filter(a => a.provider === providerKey);
                },

                getProviderDisplayName(providerKey) {
                    const names = {
                        'anthropic': 'Anthropic',
                        'openai': 'OpenAI',
                        'claude_code': 'Claude Code',
                        'codex': 'Codex',
                        'cursor_agent': 'Cursor Agent',
                        'opencode': 'OpenCode Go',
                        'openai_compatible': 'OpenAI Compatible'
                    };
                    return names[providerKey] || providerKey;
                },

                getModelDisplayLabel(providerKey, modelId) {
                    const modelEntry = this.providers?.[providerKey]?.models?.[modelId];
                    const displayName = typeof modelEntry === 'string' ? modelEntry : modelEntry?.name;
                    if (displayName && displayName !== modelId) {
                        return displayName + ' [' + modelId + ']';
                    }
                    return modelId;
                },

                getProviderColorClass(providerKey) {
                    const colors = {
                        'anthropic': 'bg-orange-500',
                        'openai': 'bg-green-500',
                        'claude_code': 'bg-purple-500',
                        'codex': 'bg-blue-500',
                        'cursor_agent': 'bg-indigo-500',
                        'opencode': 'bg-rose-500',
                        'openai_compatible': 'bg-teal-500'
                    };
                    return colors[providerKey] || 'bg-gray-500';
                },

                getStatusColorClass(status) {
                    const colors = {
                        'idle': 'bg-green-600',
                        'processing': 'bg-blue-600',
                        'archived': 'bg-gray-600',
                        'failed': 'bg-red-600'
                    };
                    return colors[status] || 'bg-gray-600';
                },

                getStatusIconClass(status) {
                    // Note: 'processing' status uses SVG spinner in templates, not this function
                    const icons = {
                        'idle': 'fa-solid fa-check',
                        'archived': 'fa-solid fa-box-archive',
                        'failed': 'fa-solid fa-triangle-exclamation'
                    };
                    return icons[status] || 'fa-solid fa-check';
                },

                getConversationStatus(screenId) {
                    const screen = this.getScreen(screenId);
                    if (!screen || screen.type !== 'chat') return 'idle';
                    // For active screen, prefer currentConversationStatus (most up-to-date via SSE)
                    if (
                        screenId === this.activeScreenId &&
                        this.currentConversationStatus &&
                        screen.conversation?.uuid === this.currentConversationUuid
                    ) {
                        return this.currentConversationStatus;
                    }
                    return screen.conversation?.status || 'idle';
                },

                getActiveTabCount(session) {
                    if (!session.screens) return 0;
                    return session.screens.filter(s => {
                        if (!s) return false;
                        if (s.type === 'panel') return true;
                        return s.conversation?.status !== 'archived';
                    }).length;
                },

                getSessionStatus(session) {
                    if (session.is_archived) return 'archived';

                    const chatConversations = (session.screens || [])
                        .filter(s => s.type === 'chat' && s.conversation && s.conversation.status !== 'archived')
                        .map(s => s.conversation);

                    if (chatConversations.length === 0) return 'idle';

                    // Any conversation processing → processing takes priority
                    if (chatConversations.some(c => c.status === 'processing')) return 'processing';

                    // Otherwise: status of the latest non-archived conversation by last_activity_at
                    const sorted = [...chatConversations].sort((a, b) => {
                        const aTime = a.last_activity_at ? new Date(a.last_activity_at).getTime() : 0;
                        const bTime = b.last_activity_at ? new Date(b.last_activity_at).getTime() : 0;
                        return bTime - aTime;
                    });

                    return sorted[0].status || 'idle';
                },

                async selectAgent(agent, closeModal = true, { syncBackend = true } = {}) {
                    if (!agent) return;

                    // A started chat cannot change provider. Open a new chat tab in this
                    // session so the chosen agent is selectable without leaving the session.
                    if (syncBackend && this.conversationProvider && agent.provider !== this.conversationProvider) {
                        if (closeModal) {
                            this.showAgentSelector = false;
                        }
                        await this.addChatScreen(agent.id);
                        return;
                    }

                    // If we have an active conversation AND we're switching to a different agent,
                    // update the backend first. This ensures the next message uses the new agent's
                    // system prompt and tools. Skip backend sync for auto-select paths (e.g., workspace switch).
                    if (syncBackend && this.currentConversationUuid && agent.id !== this.currentAgentId) {
                        try {
                            const response = await fetch(`/api/conversations/${this.currentConversationUuid}/agent`, {
                                method: 'PATCH',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                                },
                                body: JSON.stringify({
                                    agent_id: agent.id,
                                    sync_settings: true
                                })
                            });

                            if (!response.ok) {
                                console.error('Failed to switch agent on backend:', response.status);
                                this.errorMessage = 'Failed to switch agent. Please try again.';
                                return;
                            }
                            this.debugLog('Agent switched on backend', { agentId: agent.id, conversation: this.currentConversationUuid });
                        } catch (err) {
                            console.error('Error switching agent:', err);
                            this.errorMessage = 'Failed to switch agent. Please try again.';
                            return;
                        }
                    }

                    this.currentAgentId = agent.id;
                    this.provider = agent.provider;
                    this.model = agent.model;
                    this.updateModels();

                    // Fetch skills for autocomplete
                    this.fetchSkills();

                    // Load agent's reasoning settings from reasoning_config JSON
                    const rc = agent.reasoning_config || {};
                    this.anthropicThinkingBudget = rc.budget_tokens || 0;
                    this.openaiReasoningEffort = rc.effort || 'none';
                    this.openaiCompatibleReasoningEffort = rc.effort || 'none';
                    this.claudeCodeThinkingTokens = rc.thinking_tokens || 0;
                    this.responseLevel = agent.response_level || 1;

                    // Load allowed tools
                    this.claudeCodeAllowedTools = agent.allowed_tools || [];

                    if (closeModal) {
                        this.showAgentSelector = false;
                    }
                },

                // ==================== System Prompt Preview Methods ====================

                async openSystemPromptPreview() {
                    if (!this.currentAgentId) return;

                    // Get the current agent
                    const agent = this.agents.find(a => a.id === this.currentAgentId);
                    if (!agent) return;

                    // Increment nonce to handle rapid agent switching (stale response guard)
                    const myNonce = ++this._systemPromptPreviewNonce;

                    // Reset state
                    this.systemPromptPreview = {
                        loading: true,
                        error: null,
                        agentName: agent.name,
                        sections: [],
                        totalTokens: 0,
                        expandedSections: {},
                        rawViewSections: {},
                        copied: false,
                    };
                    this.showSystemPromptPreview = true;

                    try {
                        const response = await fetch(`/api/agents/${this.currentAgentId}/system-prompt-preview`);
                        if (!response.ok) {
                            throw new Error('Failed to fetch system prompt preview');
                        }

                        // Discard stale response if user switched agents while fetching
                        if (myNonce !== this._systemPromptPreviewNonce) return;

                        const data = await response.json();
                        this.systemPromptPreview.sections = data.sections || [];
                        this.systemPromptPreview.totalTokens = data.estimated_tokens || 0;
                        this.systemPromptPreview.loading = false;
                    } catch (err) {
                        // Discard stale error if user switched agents while fetching
                        if (myNonce !== this._systemPromptPreviewNonce) return;

                        console.error('Failed to fetch system prompt preview:', err);
                        this.systemPromptPreview.error = err.message || 'Failed to load system prompt';
                        this.systemPromptPreview.loading = false;
                    }
                },

                toggleSystemPromptSection(path) {
                    if (this.systemPromptPreview.expandedSections[path]) {
                        delete this.systemPromptPreview.expandedSections[path];
                    } else {
                        this.systemPromptPreview.expandedSections[path] = true;
                    }
                },

                toggleSystemPromptRawView(path) {
                    if (this.systemPromptPreview.rawViewSections[path]) {
                        delete this.systemPromptPreview.rawViewSections[path];
                    } else {
                        this.systemPromptPreview.rawViewSections[path] = true;
                    }
                },

                toggleAllSystemPromptSections() {
                    const hasExpanded = Object.keys(this.systemPromptPreview.expandedSections).length > 0;
                    if (hasExpanded) {
                        // Collapse all
                        this.systemPromptPreview.expandedSections = {};
                    } else {
                        // Expand all sections (recursively build paths)
                        const expanded = {};
                        const buildPaths = (sections, prefix = '') => {
                            sections.forEach((section, idx) => {
                                const path = prefix ? `${prefix}.${idx}` : String(idx);
                                expanded[path] = true;
                                if (section.children && section.children.length > 0) {
                                    buildPaths(section.children, path);
                                }
                            });
                        };
                        buildPaths(this.systemPromptPreview.sections);
                        this.systemPromptPreview.expandedSections = expanded;
                    }
                },

                flattenSystemPromptSections(sections) {
                    let parts = [];
                    for (const section of sections) {
                        if (section.content) parts.push(section.content);
                        if (section.children && section.children.length > 0) {
                            parts.push(this.flattenSystemPromptSections(section.children));
                        }
                    }
                    return parts.filter(p => p).join('\n\n');
                },

                async copySystemPrompt() {
                    const fullPrompt = this.flattenSystemPromptSections(this.systemPromptPreview.sections);
                    try {
                        await navigator.clipboard.writeText(fullPrompt);
                        this.systemPromptPreview.copied = true;
                        setTimeout(() => {
                            this.systemPromptPreview.copied = false;
                        }, 2000);
                    } catch (err) {
                        console.error('Failed to copy:', err);
                    }
                },

                parseMarkdownForSystemPrompt(text) {
                    if (!text) return '';
                    return window.stripAlpineDirectives(marked.parse(text));
                },

                // ==================== Workspace Methods ====================

                async fetchWorkspaces() {
                    try {
                        const response = await fetch('/api/workspaces');
                        if (response.ok) {
                            this.workspaces = await response.json();
                            this.debugLog('Workspaces loaded', { count: this.workspaces.length });
                        }
                    } catch (err) {
                        console.error('Failed to fetch workspaces:', err);
                    }
                },

                async fetchActiveWorkspace() {
                    try {
                        const response = await fetch('/api/workspaces/active');
                        if (response.ok) {
                            const data = await response.json();
                            if (data.workspace) {
                                this.currentWorkspace = data.workspace;
                                this.currentWorkspaceId = data.workspace.id;
                                // Store last session ID for init() to use when no URL session
                                this._lastSessionIdFromWorkspace = data.last_session_id || null;
                                // Check if workspace has a default session template
                                this.workspaceHasDefaultTemplate = !!(data.workspace.default_session_template?.screen_order?.length);
                                this.debugLog('Active workspace loaded', { workspace: data.workspace.name, lastSessionId: data.last_session_id });
                            }
                        }
                    } catch (err) {
                        console.error('Failed to fetch active workspace:', err);
                    }
                },

                async openWorkspaceSelector() {
                    this.showWorkspaceSelector = true;
                    if (this.workspaces.length === 0) {
                        this.workspacesLoading = true;
                        await this.fetchWorkspaces();
                        this.workspacesLoading = false;
                    }
                },

                async selectWorkspace(workspace) {
                    if (!workspace || workspace.id === this.currentWorkspaceId) {
                        this.showWorkspaceSelector = false;
                        return;
                    }

                    // Increment version to guard against stale async operations on rapid switch
                    const switchVersion = ++this._workspaceSwitchVersion;

                    try {
                        const response = await fetch(`/api/workspaces/active/${workspace.id}`, {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                            }
                        });

                        // Abort if user switched to another workspace while we were fetching
                        if (this._workspaceSwitchVersion !== switchVersion) {
                            this.debugLog('Workspace switch aborted (stale)', { attempted: workspace.name, version: switchVersion });
                            return;
                        }

                        if (response.ok) {
                            const data = await response.json();
                            this.currentWorkspace = workspace;
                            this.currentWorkspaceId = workspace.id;
                            // Update default template state for new workspace
                            this.workspaceHasDefaultTemplate = !!(workspace.default_session_template?.screen_order?.length);
                            this.showWorkspaceSelector = false;
                            this.debugLog('Workspace switched', { workspace: workspace.name, lastSession: data.last_session_id });

                            // Clear ALL old workspace state before loading new data
                            // IMPORTANT: Include messages to prevent stale conversation content
                            this._messageStore.clearMessages();
                            this.agents = [];
                            this.currentAgentId = null;
                            this.currentConversationUuid = null;
                            this.currentSession = null;
                            this.screens = [];
                            this.activeScreenId = null;

                            // Reload sessions and agents for the new workspace
                            await this.fetchSessions();
                            if (this._workspaceSwitchVersion !== switchVersion) return; // Stale

                            await this.fetchAgents();
                            if (this._workspaceSwitchVersion !== switchVersion) return; // Stale

                            // Restore last session for this workspace, or start new
                            if (data.last_session_id) {
                                if (this._workspaceSwitchVersion !== switchVersion) return; // Stale
                                // Try to load directly by ID - loadSession handles 404 gracefully
                                try {
                                    await this.loadSession(data.last_session_id);
                                } catch {
                                    // Session was deleted - create new
                                    await this.newSession();
                                }
                            } else {
                                await this.newSession();
                            }
                        } else {
                            console.error('Failed to switch workspace:', response.status);
                            this.errorMessage = 'Failed to switch workspace. Please try again.';
                        }
                    } catch (err) {
                        console.error('Error switching workspace:', err);
                        this.errorMessage = 'Failed to switch workspace. Please try again.';
                    }
                },

                // ==================== End Workspace Methods ====================

                async fetchSettings() {
                    try {
                        const response = await fetch('/api/settings/chat-defaults');
                        const data = await response.json();

                        // Apply saved defaults (only if provider is available)
                        if (data.provider && this.providers[data.provider]?.available) {
                            this.provider = data.provider;
                            this.updateModels();
                        }
                        if (data.model && this.availableModels[data.model]) {
                            this.model = data.model;
                        }
                        if (data.response_level !== undefined) {
                            this.responseLevel = data.response_level;
                        }
                        // Provider-specific reasoning settings
                        if (data.anthropic_thinking_budget !== undefined) {
                            this.anthropicThinkingBudget = data.anthropic_thinking_budget;
                        }
                        if (data.openai_reasoning_effort !== undefined) {
                            this.openaiReasoningEffort = data.openai_reasoning_effort;
                        }
                        if (data.openai_compatible_reasoning_effort !== undefined) {
                            this.openaiCompatibleReasoningEffort = data.openai_compatible_reasoning_effort;
                        }
                        if (data.claude_code_thinking_tokens !== undefined) {
                            this.claudeCodeThinkingTokens = data.claude_code_thinking_tokens;
                        }
                        if (data.claude_code_allowed_tools !== undefined) {
                            // If empty array, default to all tools selected
                            const savedTools = data.claude_code_allowed_tools || [];
                            this.claudeCodeAllowedTools = savedTools.length > 0
                                ? savedTools
                                : [...this.claudeCodeAvailableTools];
                        }
                    } catch (err) {
                        console.error('Failed to fetch settings:', err);
                    }
                },

                async saveDefaultSettings() {
                    // Only save if we're not in a conversation (these are defaults for new conversations)
                    if (this.currentConversationUuid) return;

                    try {
                        await fetch('/api/settings/chat-defaults', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({
                                provider: this.provider,
                                model: this.model,
                                response_level: this.responseLevel,
                                // Provider-specific reasoning settings
                                anthropic_thinking_budget: this.anthropicThinkingBudget,
                                openai_reasoning_effort: this.openaiReasoningEffort,
                                openai_compatible_reasoning_effort: this.openaiCompatibleReasoningEffort,
                                claude_code_thinking_tokens: this.claudeCodeThinkingTokens,
                                claude_code_allowed_tools: this.claudeCodeAllowedTools,
                            })
                        });
                    } catch (err) {
                        console.error('Failed to save settings:', err);
                    }
                },

                async fetchPricing() {
                    try {
                        const response = await fetch('/api/pricing');
                        const data = await response.json();
                        // Flatten the provider-grouped structure into our flat modelPricing
                        if (data.pricing) {
                            for (const [provider, models] of Object.entries(data.pricing)) {
                                for (const [modelId, pricing] of Object.entries(models)) {
                                    this.modelPricing[modelId] = pricing;
                                }
                            }
                        }
                    } catch (err) {
                        console.error('Failed to fetch pricing:', err);
                        // Fall back to defaults already in modelPricing
                    }
                },

                updateModels() {
                    if (this.providers[this.provider]) {
                        this.availableModels = this.providers[this.provider].models || {};
                        const models = Object.keys(this.availableModels);
                        if (models.length > 0 && !this.availableModels[this.model]) {
                            this.model = models[0];
                        }
                    }
                },

                // Get short display name for a model ID
                getModelDisplayName(modelId) {
                    if (!modelId) return '';
                    // Check all providers for the model name
                    for (const [providerKey, provider] of Object.entries(this.providers)) {
                        if (provider.models?.[modelId]?.name) {
                            return provider.models[modelId].name;
                        }
                    }
                    // Fallback: extract readable name from model ID
                    return modelId.replace(/^claude-/, '').replace(/^gpt-/, 'GPT-').replace(/-\d+$/, '');
                },

                // Start polling for sidebar updates (every 30s)
                startSidebarPolling() {
                    // Clear any existing interval
                    if (this.sidebarPollInterval) {
                        clearInterval(this.sidebarPollInterval);
                    }

                    this.sidebarPollInterval = setInterval(() => {
                        this.checkForSidebarUpdates();
                    }, 30000); // 30 seconds
                },

                // Stop polling (e.g., on page unload)
                stopSidebarPolling() {
                    if (this.sidebarPollInterval) {
                        clearInterval(this.sidebarPollInterval);
                        this.sidebarPollInterval = null;
                    }
                },

                // Check if sidebar needs refreshing
                async checkForSidebarUpdates() {
                    // Skip if no workspace is active or search filter is active
                    if (!this.currentWorkspaceId || this.sessionSearchQuery) {
                        return;
                    }

                    try {
                        const response = await fetch(`/api/sessions/latest-activity?workspace_id=${this.currentWorkspaceId}`);
                        const data = await response.json();

                        // If there's new activity, refresh the sessions list
                        if (data.latest_activity_at && data.latest_activity_at !== this.cachedLatestActivity) {
                            this.debugLog('Sidebar: new activity detected, refreshing');
                            await this.refreshSidebar();
                        }
                    } catch (err) {
                        console.error('Failed to check for sidebar updates:', err);
                    }
                },

                // Refresh sidebar without losing scroll position or current selection
                async refreshSidebar() {
                    // Skip if no workspace ID
                    if (!this.currentWorkspaceId) {
                        return;
                    }

                    try {
                        const pageSize = this.sessionsPerPage;
                        const params = new URLSearchParams({
                            workspace_id: this.currentWorkspaceId,
                            include_archived: this.showArchivedSessions ? '1' : '0',
                            per_page: Math.min(200, Math.max(pageSize, this.sessionsPage * pageSize)).toString(),
                        });
                        const response = await fetch(`/api/sessions?${params}`);
                        if (!response.ok) {
                            console.error('Failed to refresh sidebar:', response.status);
                            return;
                        }
                        const data = await response.json();
                        const newSessions = data.data || [];

                        // Update cached latest activity
                        if (newSessions.length > 0) {
                            this.cachedLatestActivity = newSessions[0].updated_at;
                        }

                        // Merge new sessions with any additional pages already loaded
                        const newIds = new Set(newSessions.map(s => s.id));
                        const extraSessions = this.sessions.filter(s => !newIds.has(s.id));
                        this.sessions = [...newSessions, ...extraSessions];

                        // Re-sync live SSE status into freshly loaded sidebar data to prevent
                        // flicker when the backend hasn't persisted the latest status yet
                        if (this.currentConversationStatus && this.currentSession?.id) {
                            const activeScreen = this.getScreen(this.activeScreenId);
                            if (activeScreen?.type === 'chat' && activeScreen.conversation_id) {
                                const sidebarSession = this.sessions.find(s => s.id === this.currentSession.id);
                                const screenInSidebar = sidebarSession?.screens?.find(
                                    sc => sc.conversation?.id === activeScreen.conversation_id
                                );
                                if (screenInSidebar?.conversation) {
                                    screenInSidebar.conversation.status = this.currentConversationStatus;
                                }
                            }
                        }

                        // Don't reset sessionsPage — keep it at the user's scroll depth so
                        // fetchMoreSessions continues from the right position.
                        // Compute last_page relative to the standard page size that
                        // fetchMoreSessions uses, not the inflated per_page we sent.
                        this.sessionsLastPage = data.total ? Math.ceil(data.total / pageSize) : 1;
                    } catch (err) {
                        console.error('Failed to refresh sidebar:', err);
                    }
                },

                async newConversation() {
                    this.persistSessionUi();
                    this.prompt = '';
                    // Reset all stream state before switching
                    this._streamStore.prepareForConversationSwitch();
                    this.isStreaming = false;
                    // Invalidate any in-flight conversation loads so stale responses
                    // fail their guard checks instead of restoring old state
                    this.loadingConversation = false;
                    this._loadingConversationUuid = null;

                    this.currentConversationUuid = null;
                    this.currentConversationStatus = null; // Reset status for new conversation
                    this.currentConversationTitle = null; // Reset title for new conversation
                    this.conversationProvider = null; // Reset for new conversation
                    this._messageStore.clearMessages();
                    this.hasMoreMessages = false;
                    this.oldestLoadedTurn = null;
                    this.loadingEarlierMessages = false;

                    // Clear session/screen state for new conversation
                    this.currentSession = null;
                    this.screens = [];
                    this.activeScreenId = null;
                    this._screenMap = {};
                    this.sessionCost = 0;
                    this.totalTokens = 0;
                    this.inputTokens = 0;
                    this.outputTokens = 0;
                    this.cacheCreationTokens = 0;
                    this.cacheReadTokens = 0;
                    this.resetContextTracking();

                    // Clear URL to base path
                    this.updateSessionUrl(null);

                    // Re-fetch agents and reload current agent's settings
                    await this.fetchAgents();

                    // Force reload agent settings (fetchAgents skips if agent already selected)
                    if (this.currentAgentId) {
                        const agent = this.agents.find(a => a.id === this.currentAgentId);
                        if (agent) {
                            this.selectAgent(agent, false);
                        }
                    }
                },

                async toggleArchiveConversation(screenId = null) {
                    // Note: API routes don't use CSRF middleware - Laravel excludes it by design for stateless APIs
                    // If screenId provided, use that screen; otherwise use active screen
                    const targetScreenId = screenId || this.activeScreenId;
                    const screen = this.getScreen(targetScreenId);

                    // Panel screens have no conversation - fall back to close
                    if (screen?.type === 'panel') {
                        return this.closeScreen(targetScreenId);
                    }

                    const conversationUuid = screen?.conversation?.uuid;
                    if (!conversationUuid) return;

                    const isArchived = screen?.conversation?.status === 'archived';
                    const action = isArchived ? 'unarchive' : 'archive';

                    try {
                        const response = await fetch(`/api/conversations/${conversationUuid}/${action}`, {
                            method: 'POST'
                        });
                        if (!response.ok) throw new Error(`HTTP ${response.status}`);

                        // Update local state - 'idle' is intentional for unarchive since completed
                        // conversations naturally rest at 'idle', and 'failed' ones can be retried
                        const newStatus = isArchived ? 'idle' : 'archived';

                        // Update currentConversationStatus if targeting the active screen
                        if (targetScreenId === this.activeScreenId) {
                            this.currentConversationStatus = newStatus;
                        }

                        // Find adjacent screen BEFORE updating status (visibleScreenOrder filters archived)
                        // Only switch screens when archiving the ACTIVE screen
                        const isArchivingActiveScreen = !isArchived && targetScreenId === this.activeScreenId;
                        const adjacentScreen = isArchivingActiveScreen ? this.findAdjacentScreenId(targetScreenId) : null;

                        // Also update the screen's conversation status in local data
                        if (screen?.conversation) {
                            screen.conversation.status = newStatus;
                        }

                        // If archiving the active screen, switch to adjacent visible screen (prefer left)
                        if (!isArchived) {
                            if (adjacentScreen) {
                                this.activateScreen(adjacentScreen);
                            }
                            this.showToast('Chat archived');
                        } else {
                            this.showToast('Chat restored');
                        }
                    } catch (err) {
                        console.error('Failed to toggle archive:', err);
                        this.showError('Failed to ' + action + ' conversation');
                    }
                },

                async deleteConversation() {
                    // Note: API routes don't use CSRF middleware - Laravel excludes it by design for stateless APIs
                    if (!this.currentConversationUuid) return;

                    if (!confirm('Are you sure you want to delete this conversation?\n\nThis is a soft delete - the conversation will be hidden but can be recovered directly through the database if needed.')) {
                        return;
                    }

                    try {
                        const response = await fetch(`/api/conversations/${this.currentConversationUuid}`, {
                            method: 'DELETE'
                        });
                        if (!response.ok) throw new Error(`HTTP ${response.status}`);

                        // Reset to new conversation
                        this.newConversation();
                    } catch (err) {
                        console.error('Failed to delete conversation:', err);
                        this.showError('Failed to delete conversation');
                    }
                },

                openRenameModal() {
                    if (!this.currentConversationUuid) return;
                    this.renameTitle = this.currentConversationTitle || '';
                    // Get tab_label from current screen's conversation
                    const screen = this.getScreen(this.activeScreenId);
                    this.renameTabLabel = screen?.conversation?.tab_label || '';
                    this.showRenameModal = true;
                    // Focus input after modal opens
                    this.$nextTick(() => {
                        this.$refs.renameTitleInput?.focus();
                        this.$refs.renameTitleInput?.select();
                    });
                },

                async saveConversationTitle() {
                    if (!this.currentConversationUuid || !this.renameTitle.trim()) return;

                    // Enforce max character limit
                    if (this.renameTitle.trim().length > window.TITLE_MAX_LENGTH) {
                        this.showError(`Title cannot exceed ${window.TITLE_MAX_LENGTH} characters`);
                        return;
                    }

                    this.renameSaving = true;
                    try {
                        const response = await fetch(`/api/conversations/${this.currentConversationUuid}/title`, {
                            method: 'PATCH',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                            },
                            body: JSON.stringify({
                                title: this.renameTitle.trim(),
                                tab_label: this.renameTabLabel.trim() || null
                            })
                        });

                        if (!response.ok) throw new Error(`HTTP ${response.status}`);

                        const data = await response.json();
                        this.currentConversationTitle = data.title;

                        // Also update the screen in the current session if this conversation is displayed
                        if (this.activeScreenId && this.screens) {
                            const screen = this.getScreen(this.activeScreenId);
                            if (screen?.type === 'chat' && screen.conversation?.uuid === this.currentConversationUuid) {
                                screen.conversation.title = data.title;
                                screen.conversation.tab_label = data.tab_label;
                            }
                        }

                        this.showRenameModal = false;
                    } catch (err) {
                        console.error('Failed to rename conversation:', err);
                        this.showError('Failed to rename conversation');
                    } finally {
                        this.renameSaving = false;
                    }
                },

                // Open the combined session edit modal (session name + chat labels)
                openSessionEditModal() {
                    if (!this.currentSession) return;

                    this.sessionEditName = this.currentSession.name || '';

                    // Build list of chat screens with their numbers and labels
                    this.sessionEditChats = [];
                    if (this.screens && this.visibleScreenOrder) {
                        for (const screenId of this.visibleScreenOrder) {
                            const screen = this.getScreen(screenId);
                            if (screen?.type === 'chat') {
                                this.sessionEditChats.push({
                                    screenId: screenId,
                                    chatNumber: screen.chat_number || '?',
                                    label: screen.conversation?.tab_label || ''
                                });
                            }
                        }
                    }

                    this.showSessionEditModal = true;

                    // Auto-focus and select session name input on desktop only
                    // Use setTimeout to wait for modal transition (200ms) to complete
                    // Note: Can't use $refs because modal has its own x-data scope
                    if (this.windowWidth >= 768) {
                        setTimeout(() => {
                            const input = document.getElementById('session-edit-name-input');
                            if (input) {
                                input.focus();
                                input.select();
                            }
                        }, 250);
                    }
                },

                async saveSessionEdit() {
                    if (!this.currentSession || !this.sessionEditName.trim()) return;

                    // Enforce max character limit for session name
                    if (this.sessionEditName.trim().length > window.TITLE_MAX_LENGTH) {
                        this.showError(`Session name cannot exceed ${window.TITLE_MAX_LENGTH} characters`);
                        return;
                    }

                    this.sessionEditSaving = true;
                    try {
                        // Save session name
                        const sessionResponse = await fetch(`/api/sessions/${this.currentSession.id}`, {
                            method: 'PATCH',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                            },
                            body: JSON.stringify({ name: this.sessionEditName.trim() })
                        });

                        if (!sessionResponse.ok) throw new Error(`HTTP ${sessionResponse.status}`);

                        const sessionData = await sessionResponse.json();
                        this.currentSession.name = sessionData.name;

                        // Update in sidebar (use this.sessions as source of truth, not filteredSessions)
                        const sessionInList = this.sessions.find(s => s.id === this.currentSession.id);
                        if (sessionInList) {
                            sessionInList.name = sessionData.name;
                        }

                        // Save chat labels (update each conversation's tab_label)
                        const failedLabels = [];
                        for (const chat of this.sessionEditChats) {
                            const screen = this.getScreen(chat.screenId);
                            if (!screen?.conversation?.uuid) continue;

                            const currentLabel = screen.conversation.tab_label || '';
                            const newLabel = chat.label.trim();

                            // Only update if changed
                            if (currentLabel !== newLabel) {
                                const convResponse = await fetch(`/api/conversations/${screen.conversation.uuid}/title`, {
                                    method: 'PATCH',
                                    headers: {
                                        'Content-Type': 'application/json',
                                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                                    },
                                    body: JSON.stringify({
                                        title: screen.conversation.title || 'Chat',
                                        tab_label: newLabel || null
                                    })
                                });

                                if (convResponse.ok) {
                                    // Update local state
                                    screen.conversation.tab_label = newLabel || null;
                                } else {
                                    failedLabels.push(chat.chatNumber);
                                }
                            }
                        }

                        if (failedLabels.length > 0) {
                            this.showError(`Failed to save label(s) for chat ${failedLabels.join(', ')}`);
                            return;
                        }

                        this.showSessionEditModal = false;
                    } catch (err) {
                        console.error('Failed to save session:', err);
                        this.showError('Failed to save session');
                    } finally {
                        this.sessionEditSaving = false;
                    }
                },

                async loadConversation(uuid, skipWorkspaceCheck = false) {
                    // Skip if already loading this exact conversation
                    if (this._loadingConversationUuid === uuid) {
                        return;
                    }

                    // Show loading overlay and track which conversation is loading
                    this.loadingConversation = true;
                    this._loadingConversationUuid = uuid;

                    // Reset all stream state before switching conversations
                    this._streamStore.prepareForConversationSwitch();

                    try {
                        const response = await fetch(this.buildConversationShowUrl(uuid, {
                            includeSessionScreens: true,
                            aroundTurn: this.pendingScrollToTurn,
                        }));
                        if (!response.ok) {
                            throw new Error(`HTTP ${response.status}`);
                        }
                        const data = await response.json();
                        if (!data?.conversation) {
                            throw new Error('Missing conversation payload');
                        }

                        // Guard: abort if user switched to different conversation during fetch
                        if (this._loadingConversationUuid !== uuid) {
                            return;
                        }

                        // Check if conversation belongs to a different workspace
                        const conversationWorkspaceId = data.conversation.workspace_id;
                        if (!skipWorkspaceCheck && conversationWorkspaceId && conversationWorkspaceId !== this.currentWorkspaceId) {
                            // Find workspace in list, or fetch it
                            let targetWorkspace = this.workspaces.find(w => w.id === conversationWorkspaceId);
                            if (!targetWorkspace) {
                                await this.fetchWorkspaces();
                                targetWorkspace = this.workspaces.find(w => w.id === conversationWorkspaceId);
                            }

                            if (!targetWorkspace) {
                                console.error('Workspace not found for conversation', { conversationWorkspaceId });
                                this.showError('Cannot load conversation: workspace not found');
                                this.loadingConversation = false;
                                this._loadingConversationUuid = null;
                                return;
                            }

                            try {
                                // Switch to the workspace (but skip loading last conversation since we want this one)
                                const switchResponse = await fetch(`/api/workspaces/active/${conversationWorkspaceId}`, {
                                    method: 'POST',
                                    headers: {
                                        'Content-Type': 'application/json',
                                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                                    }
                                });

                                if (switchResponse.ok) {
                                    this.currentWorkspace = targetWorkspace;
                                    this.currentWorkspaceId = targetWorkspace.id;

                                    // Reload sessions and agents for the new workspace
                                    await this.fetchSessions();
                                    await this.fetchAgents();

                                    // Clear the loading state before recursive call
                                    // Otherwise the duplicate load guard will block it
                                    this._loadingConversationUuid = null;

                                    // Reload conversation with new workspace context
                                    return this.loadConversation(uuid, true);
                                } else {
                                    this.loadingConversation = false;
                                    this._loadingConversationUuid = null;
                                    this.showError('Failed to switch workspace');
                                    return;
                                }
                            } catch (err) {
                                console.error('Failed to switch workspace:', err);
                                this.showError('Failed to switch workspace');
                                this.loadingConversation = false;
                                this._loadingConversationUuid = null;
                                return;
                            }
                        }

                        // Only set state after validating response
                        this.currentConversationUuid = uuid;

                        // Note: URL is session-based, so we don't update it when loading a conversation
                        // The session URL is set when loadSession() is called
                        this._messageStore.clearMessages();
                        this.isAtBottom = true; // Hide scroll button during load
                        // Only enable auto-scroll if not coming from search result
                        if (this.pendingScrollToTurn === null) {
                            this.autoScrollEnabled = true;
                        }
                        this.ignoreScrollEvents = true; // Ignore scroll events until load complete

                        // Reset token counters
                        this.inputTokens = 0;
                        this.outputTokens = 0;
                        this.cacheCreationTokens = 0;
                        this.cacheReadTokens = 0;
                        this.sessionCost = 0;

                        this.applyConversationTotals(data);
                        this.applyMessagesMeta(data);

                        // Load context window tracking data
                        if (data.context) {
                            this.contextWindowSize = data.context.context_window_size || 0;
                            this.lastContextTokens = data.context.last_context_tokens || 0;
                            this.contextPercentage = data.context.usage_percentage || 0;
                            this.contextWarningLevel = data.context.warning_level || 'safe';
                        } else {
                            this.resetContextTracking();
                        }

                        // Parse messages for display using progressive rendering
                        if (data.conversation?.messages?.length > 0) {
                            await this.loadMessagesProgressively(
                                data.conversation.messages,
                                this.pendingScrollToTurn,
                                uuid
                            );
                        } else {
                            // No messages - clear loading overlay immediately
                            this.loadingConversation = false;
                            this._loadingConversationUuid = null;
                            // First message of a new chat may not be saved yet
                            this.restorePendingUserMessages(uuid);
                        }

                        // Update provider/model from conversation
                        if (data.conversation?.provider_type) {
                            this.provider = data.conversation.provider_type;
                            // Only lock provider (for mid-conversation agent filtering) if conversation has messages
                            // New conversations should allow switching to any agent/provider
                            const hasMessages = data.conversation.messages && data.conversation.messages.length > 0;
                            this.conversationProvider = hasMessages ? data.conversation.provider_type : null;
                            this.updateModels(); // Refresh available models for this provider
                        }
                        if (data.conversation?.model) {
                            this.model = data.conversation.model;
                        }

                        // Update conversation status for header badge
                        this.currentConversationStatus = data.conversation?.status || 'idle';

                        // Update conversation title for header
                        this.currentConversationTitle = data.conversation?.title || null;

                        // Load session and screens if available. Never clear an
                        // existing session just because this payload omitted nested
                        // session data — that hides the screen-tab bar until refresh.
                        console.log('[DEBUG] Screen data:', data.conversation?.screen);
                        console.log('[DEBUG] Session data:', data.conversation?.screen?.session);
                        if (data.conversation?.screen?.session) {
                            console.log('[DEBUG] Loading session from conversation');
                            await this.loadSessionFromConversation(data.conversation.screen.session);
                            this.activeScreenId = data.conversation.screen.id;
                            console.log('[DEBUG] currentSession set:', this.currentSession);
                            console.log('[DEBUG] activeScreenId set:', this.activeScreenId);
                        } else if (data.conversation?.screen?.session_id && this.currentSession?.id !== data.conversation.screen.session_id) {
                            await this.loadSession(data.conversation.screen.session_id);
                            this.activeScreenId = data.conversation.screen.id;
                        } else if (data.conversation?.screen?.id) {
                            this.activeScreenId = data.conversation.screen.id;
                        }

                        // Set agent from conversation (don't use selectAgent which would PATCH backend)
                        // If agents not yet loaded, fetch them first
                        if (this.agents.length === 0) {
                            await this.fetchAgents();
                        }

                        if (data.conversation?.agent_id) {
                            const agent = this.agents.find(a => a.id === data.conversation.agent_id);
                            if (agent) {
                                // Set agent state directly - don't call selectAgent() as that
                                // would try to PATCH the backend (designed for user-initiated switches)
                                this.currentAgentId = agent.id;
                                this.claudeCodeAllowedTools = agent.allowed_tools || [];
                                // Clear any stale skill state and refresh for this agent
                                this.clearActiveSkill();
                                this.fetchSkills();
                            } else {
                                console.warn(`Agent ${data.conversation.agent_id} not found in available agents`);
                                this.currentAgentId = null;
                            }
                        } else {
                            // Conversation has no agent - use default agent for NEW conversations (no messages)
                            const hasMessages = data.conversation.messages && data.conversation.messages.length > 0;
                            if (!hasMessages && this.agents.length > 0) {
                                // New conversation: select default agent
                                const defaultAgent = this.agents.find(a => a.is_default) || this.agents[0];
                                if (defaultAgent) {
                                    this.currentAgentId = defaultAgent.id;
                                    this.claudeCodeAllowedTools = defaultAgent.allowed_tools || [];
                                    this.provider = defaultAgent.provider;
                                    this.model = defaultAgent.model;
                                    this.clearActiveSkill();
                                    this.fetchSkills();
                                    this.updateModels();
                                }
                            } else {
                                // Existing conversation without agent - leave as null
                                this.currentAgentId = null;
                            }
                        }

                        // Load provider-specific reasoning settings from conversation's reasoning_config JSON
                        this.responseLevel = data.conversation?.response_level ?? 1;
                        const convRc = data.conversation?.reasoning_config || {};
                        this.anthropicThinkingBudget = convRc.budget_tokens ?? 0;
                        this.openaiReasoningEffort = convRc.effort ?? 'none';
                        this.openaiCompatibleReasoningEffort = convRc.effort ?? 'none';
                        this.claudeCodeThinkingTokens = convRc.thinking_tokens ?? 0;

                        // Note: scrolling is handled inside loadMessagesProgressively
                        // Clear pendingScrollToTurn since it was passed to loadMessagesProgressively
                        this.pendingScrollToTurn = null;

                        // Re-enable scroll event handling after scroll completes
                        this.$nextTick(() => {
                            this.ignoreScrollEvents = false;
                        });

                        // Check if there's an active stream for this conversation
                        await this.checkAndReconnectStream(uuid);
                        await this.syncFollowUpsFromServer();

                    } catch (err) {
                        this.loadingConversation = false;
                        this._loadingConversationUuid = null;
                        console.error('Failed to load conversation:', err);
                        this.showError('Failed to load conversation');
                        // Reset local state and clear URL without creating a back-button loop
                        this.currentConversationUuid = null;
                        this._messageStore.clearMessages();
                        this.updateSessionUrl(null, { replace: true });
                    }
                },

                // ===== Sessions & Screens =====

                // Fetch sessions for current workspace (first page)
                async fetchSessions() {
                    console.log('[DEBUG] fetchSessions called, workspaceId:', this.currentWorkspaceId);
                    if (!this.currentWorkspaceId) {
                        console.log('[DEBUG] fetchSessions: No workspace ID, returning early');
                        return;
                    }

                    try {
                        const params = new URLSearchParams({
                            workspace_id: this.currentWorkspaceId,
                            include_archived: this.showArchivedSessions ? '1' : '0',
                            per_page: this.sessionsPerPage.toString(),
                        });
                        console.log('[DEBUG] fetchSessions: Fetching from /api/sessions?' + params.toString());
                        const response = await fetch(`/api/sessions?${params}`);
                        console.log('[DEBUG] fetchSessions: Response status:', response.status);
                        if (response.ok) {
                            const data = await response.json();
                            this.sessions = data.data || [];
                            this.sessionsPage = data.current_page || 1;
                            this.sessionsLastPage = data.last_page || 1;
                            console.log('[DEBUG] Fetched sessions:', this.sessions.length, 'page', this.sessionsPage, 'of', this.sessionsLastPage);
                        } else {
                            console.error('[DEBUG] fetchSessions: Non-OK response', response.status, await response.text());
                        }
                    } catch (err) {
                        console.error('Failed to fetch sessions:', err);
                    }
                },

                // Fetch more sessions (infinite scroll)
                async fetchMoreSessions() {
                    console.log('[DEBUG] fetchMoreSessions called, page:', this.sessionsPage, 'lastPage:', this.sessionsLastPage, 'loading:', this.loadingMoreSessions);
                    if (this.loadingMoreSessions || this.sessionsPage >= this.sessionsLastPage) {
                        console.log('[DEBUG] fetchMoreSessions skipped - already loading or at last page');
                        return;
                    }

                    this.loadingMoreSessions = true;
                    try {
                        const nextPage = this.sessionsPage + 1;
                        const params = new URLSearchParams({
                            workspace_id: this.currentWorkspaceId,
                            include_archived: this.showArchivedSessions ? '1' : '0',
                            per_page: this.sessionsPerPage.toString(),
                            page: nextPage.toString(),
                        });
                        console.log('[DEBUG] fetchMoreSessions fetching page:', nextPage);
                        const response = await fetch(`/api/sessions?${params}`);
                        if (response.ok) {
                            const data = await response.json();
                            const newSessions = data.data || [];

                            // Deduplicate: only add sessions not already in the array
                            // This handles race conditions with refreshSidebar which resets sessionsPage
                            const existingIds = new Set(this.sessions.map(s => s.id));
                            const uniqueNewSessions = newSessions.filter(s => !existingIds.has(s.id));

                            console.log('[DEBUG] fetchMoreSessions received:', newSessions.length, 'items,', uniqueNewSessions.length, 'unique, page:', data.current_page);
                            this.sessions = [...this.sessions, ...uniqueNewSessions];
                            this.sessionsPage = data.current_page || nextPage;
                            this.sessionsLastPage = data.last_page || this.sessionsLastPage;
                        }
                    } catch (err) {
                        console.error('Failed to fetch more sessions:', err);
                    } finally {
                        this.loadingMoreSessions = false;
                    }
                },

                // Handle sessions list scroll for infinite scroll
                handleSessionsScroll(event) {
                    const el = event.target;
                    const nearBottom = el.scrollHeight - el.scrollTop - el.clientHeight < 50;
                    if (nearBottom) {
                        this.fetchMoreSessions();
                    }
                },

                // Load a session by ID
                // replaceUrl: swap the current history entry instead of pushing one.
                // Used when auto-restoring the last session on "/" so no invisible
                // "home" entry sits behind it (mobile back gesture would land there,
                // showing an empty chat that silently creates a NEW session on send).
                async loadSession(sessionId, { replaceUrl = false } = {}) {
                    console.log('[DEBUG] loadSession called:', sessionId);
                    const previousSessionId = this.currentSession?.id;
                    if (previousSessionId && previousSessionId !== sessionId) {
                        this.persistSessionUi(previousSessionId);
                    }
                    try {
                        const response = await fetch(`/api/sessions/${sessionId}`);
                        if (!response.ok) {
                            // Typed / bookmarked URLs of deleted sessions should
                            // return to home instead of showing an error modal.
                            if (this.getSessionIdFromUrl() === sessionId) {
                                this.goToHome({ replace: true });
                                return;
                            }
                            throw new Error('Failed to load session');
                        }

                        const session = await response.json();
                        console.log('[DEBUG] Loaded session:', session.id, session.name, 'screens:', session.screens?.length);

                        // Update URL to session (only if different session)
                        if (this.currentSession?.id !== session.id) {
                            this.updateSessionUrl(session.id, { replace: replaceUrl });
                        }

                        // Save as last session for this workspace (for returning from settings - PHP session)
                        fetch(`/session/${sessionId}/last`, {
                            method: 'POST',
                            headers: {
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                            }
                        }).catch(() => {}); // Fire and forget

                        // Persist as last active session in database (survives PHP session expiry)
                        fetch(`/api/sessions/${sessionId}/active`, {
                            method: 'POST',
                            headers: {
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                            }
                        }).catch(() => {}); // Fire and forget

                        // Set session state
                        this.currentSession = session;
                        this.screens = session.screens || [];

                        if (previousSessionId !== session.id) {
                            this.restoreSessionUi(session.id);
                        }

                        // Build lookup map
                        this._screenMap = {};
                        for (const screen of this.screens) {
                            this._screenMap[screen.id] = screen;
                        }

                        // Determine which screen to show (last active or first)
                        const activeScreenId = session.last_active_screen_id || session.screen_order?.[0];
                        this.activeScreenId = activeScreenId;

                        // If it's a chat screen, load the conversation
                        const activeScreen = this.getScreen(activeScreenId);
                        if (activeScreen?.type === 'chat' && activeScreen.conversation_id) {
                            const convUuid = activeScreen.conversation?.uuid;
                            if (convUuid) {
                                // Load conversation without triggering session reload
                                await this.loadConversationForScreen(convUuid);
                            }
                        }
                        // If it's a panel screen, load the panel content
                        if (activeScreen?.type === 'panel' && activeScreen.panel_id) {
                            await this.loadPanelContent(activeScreen.panel_id);
                        }

                    } catch (err) {
                        console.error('Failed to load session:', err);
                        this.showError('Failed to load session');
                    }
                },

                // Refresh screens list without reloading conversation (for when panels are opened programmatically)
                async refreshSessionScreens() {
                    if (!this.currentSession?.id) return;

                    try {
                        const response = await fetch(`/api/sessions/${this.currentSession.id}`);
                        if (!response.ok) throw new Error('Failed to refresh session');

                        const session = await response.json();

                        // Replace currentSession so Alpine re-renders screen tabs.
                        // Nested property mutation (screen_order = ...) is easy to miss.
                        this.currentSession = {
                            ...this.currentSession,
                            ...session,
                            screen_order: session.screen_order || [],
                            last_active_screen_id: session.last_active_screen_id,
                        };
                        this.screens = session.screens || [];

                        // Rebuild lookup map
                        this._screenMap = {};
                        for (const screen of this.screens) {
                            this._screenMap[screen.id] = screen;
                        }

                        // Don't steal the active screen while the user is composing or has queued follow-ups
                        const composing = !!this.prompt.trim()
                            || this.queuedFollowUps.length > 0
                            || document.activeElement?.tagName === 'TEXTAREA';
                        if (!composing && session.last_active_screen_id && session.last_active_screen_id !== this.activeScreenId) {
                            this.activeScreenId = session.last_active_screen_id;
                            const activeScreen = this.getScreen(this.activeScreenId);

                            // If it's a panel, load its content
                            if (activeScreen?.type === 'panel' && activeScreen.panel_id) {
                                await this.loadPanelContent(activeScreen.panel_id);
                            }
                        }
                    } catch (err) {
                        console.error('Failed to refresh session screens:', err);
                    }
                },

                // Load conversation without reloading session (for screen switching)
                async loadConversationForScreen(uuid) {
                    this.loadingConversation = true;
                    this._loadingConversationUuid = uuid;
                    this._streamStore.prepareForConversationSwitch();

                    // Capture pendingScrollToTurn before loading (it will be cleared after use)
                    const targetTurn = this.pendingScrollToTurn;

                    try {
                        const response = await fetch(this.buildConversationShowUrl(uuid, {
                            aroundTurn: targetTurn,
                        }));
                        if (!response.ok) throw new Error(`HTTP ${response.status}`);
                        const data = await response.json();

                        if (this._loadingConversationUuid !== uuid) return;

                        this.currentConversationUuid = uuid;
                        // Note: Don't update URL here - URLs are session-based, not conversation-based
                        this._messageStore.clearMessages();
                        this.isAtBottom = true;
                        // Disable auto-scroll when targeting a specific turn (like loadConversation does)
                        this.autoScrollEnabled = targetTurn === null;
                        this.ignoreScrollEvents = true;

                        // Reset counters then apply full-conversation totals (not just loaded window)
                        this.inputTokens = 0;
                        this.outputTokens = 0;
                        this.cacheCreationTokens = 0;
                        this.cacheReadTokens = 0;
                        this.sessionCost = 0;
                        this.applyConversationTotals(data);
                        this.applyMessagesMeta(data);

                        // Load context tracking
                        if (data.context) {
                            this.contextWindowSize = data.context.context_window_size || 0;
                            this.lastContextTokens = data.context.last_context_tokens || 0;
                            this.contextPercentage = data.context.usage_percentage || 0;
                            this.contextWarningLevel = data.context.warning_level || 'safe';
                        }

                        // Load messages (pass targetTurn to center initial batch if searching)
                        if (data.conversation?.messages?.length > 0) {
                            await this.loadMessagesProgressively(data.conversation.messages, targetTurn, uuid);
                        } else {
                            this.loadingConversation = false;
                            this._loadingConversationUuid = null;
                            this.restorePendingUserMessages(uuid);
                        }

                        // Clear pendingScrollToTurn after applying (so later loads behave normally)
                        this.pendingScrollToTurn = null;

                        // Update provider/model
                        const hasMessages = data.conversation?.messages && data.conversation.messages.length > 0;
                        if (data.conversation?.provider_type) {
                            this.provider = data.conversation.provider_type;
                            // Only lock provider for mid-conversation agent filtering if conversation has started
                            this.conversationProvider = hasMessages ? data.conversation.provider_type : null;
                            this.updateModels();
                        }
                        if (data.conversation?.model) {
                            this.model = data.conversation.model;
                        }

                        this.currentConversationStatus = data.conversation?.status || 'idle';
                        this.currentConversationTitle = data.conversation?.title || null;

                        // Set agent
                        if (data.conversation?.agent_id) {
                            const agent = this.agents.find(a => a.id === data.conversation.agent_id);
                            if (agent) {
                                this.currentAgentId = agent.id;
                                this.claudeCodeAllowedTools = agent.allowed_tools || [];
                                this.clearActiveSkill();
                                this.fetchSkills();
                            }
                        } else if (!hasMessages && this.agents.length > 0) {
                            // New conversation without agent: use default agent
                            const defaultAgent = this.agents.find(a => a.is_default) || this.agents[0];
                            if (defaultAgent) {
                                this.currentAgentId = defaultAgent.id;
                                this.claudeCodeAllowedTools = defaultAgent.allowed_tools || [];
                                this.provider = defaultAgent.provider;
                                this.model = defaultAgent.model;
                                this.clearActiveSkill();
                                this.fetchSkills();
                                this.updateModels();
                            }
                        } else {
                            this.currentAgentId = null;
                        }

                        this.$nextTick(() => {
                            this.ignoreScrollEvents = false;
                        });

                        await this.checkAndReconnectStream(uuid);
                        await this.syncFollowUpsFromServer();

                    } catch (err) {
                        this.loadingConversation = false;
                        this._loadingConversationUuid = null;
                        console.error('Failed to load conversation:', err);
                    }
                },

                // Create a new session
                async newSession() {
                    if (!this.currentWorkspaceId) return;
                    this.persistSessionUi();

                    try {
                        const response = await fetch('/api/sessions', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({
                                workspace_id: this.currentWorkspaceId,
                                name: 'New Session',
                                create_initial_chat: true,
                            }),
                        });

                        if (!response.ok) throw new Error('Failed to create session');

                        const session = await response.json();
                        console.log('[DEBUG] Created new session:', session.id);

                        // Add to sessions list
                        this.sessions.unshift(session);

                        // Load the new session
                        await this.loadSession(session.id);

                    } catch (err) {
                        console.error('Failed to create session:', err);
                        this.showError('Failed to create session');
                    }
                },

                // Filter sessions (triggered by search input)
                filterSessions() {
                    // The filtering is done by the computed getter `filteredSessions`
                    // This method exists for the @input handler
                },

                // Clear all filters (sessions and conversation search)
                clearAllFilters() {
                    this.showArchivedSessions = false;
                    this.sessionSearchQuery = '';
                    this.sidebarSearchMode = 'sessions';
                    this.showArchivedConversations = false;
                    this.clearConversationSearch(); // Invalidates in-flight requests
                    this.fetchSessions();
                },

                // Search conversations semantically
                async searchConversations() {
                    if (!this.conversationSearchQuery.trim()) {
                        this.clearConversationSearch(); // Invalidates in-flight requests
                        return;
                    }

                    // Increment request ID to track this specific request
                    const requestId = ++this.conversationSearchRequestId;
                    this.conversationSearchLoading = true;

                    try {
                        const params = new URLSearchParams({
                            query: this.conversationSearchQuery.trim(),
                            limit: '20',
                        });
                        if (this.showArchivedConversations) {
                            params.set('include_archived', 'true');
                        }
                        const response = await fetch(`/api/conversations/search?${params}`);
                        if (!response.ok) throw new Error(`HTTP ${response.status}`);
                        const data = await response.json();

                        // Only update if this is still the latest request
                        if (requestId === this.conversationSearchRequestId) {
                            this.conversationSearchResults = data.results || [];
                        }
                    } catch (err) {
                        console.error('Failed to search conversations:', err);
                        if (requestId === this.conversationSearchRequestId) {
                            this.conversationSearchResults = [];
                        }
                    } finally {
                        if (requestId === this.conversationSearchRequestId) {
                            this.conversationSearchLoading = false;
                        }
                    }
                },

                // Clear conversation search
                clearConversationSearch() {
                    this.conversationSearchRequestId++; // Invalidate any in-flight requests
                    this.conversationSearchQuery = '';
                    this.conversationSearchResults = [];
                    this.conversationSearchLoading = false;
                },

                // Load a conversation from search result
                async loadSearchResult(result) {
                    // Close mobile drawer
                    this.showMobileDrawer = false;

                    const targetTurn = result.turn_number;

                    // If we have session info, load the session and activate the screen
                    if (result.session_id) {
                        await this.loadSession(result.session_id);

                        // Find the screen with this conversation
                        const screen = this.screens.find(s =>
                            s.conversation?.uuid === result.conversation_uuid
                        );
                        if (screen) {
                            // Set pendingScrollToTurn so loadConversationForScreen centers around it
                            this.pendingScrollToTurn = targetTurn;
                            this.autoScrollEnabled = false;

                            // If screen is already active, activateScreen returns early without loading
                            // so we need to scroll directly instead
                            if (this.activeScreenId === screen.id) {
                                this.$nextTick(() => {
                                    this.scrollToTurn(targetTurn);
                                    this.pendingScrollToTurn = null;
                                });
                            } else {
                                await this.activateScreen(screen.id);
                            }
                            return;
                        }
                    }

                    // Fallback: load conversation directly (handles pendingScrollToTurn internally)
                    this.pendingScrollToTurn = targetTurn;
                    this.autoScrollEnabled = false;
                    await this.loadConversation(result.conversation_uuid);
                },

                // Load session data from a conversation's screen.session relationship
                async loadSessionFromConversation(session) {
                    console.log('[DEBUG] loadSessionFromConversation called with session:', session?.id, session?.name);
                    console.log('[DEBUG] Session screens:', session?.screens?.length, session?.screens?.map(s => s.id));
                    console.log('[DEBUG] Session screen_order:', session?.screen_order);

                    // Nested create/show payloads often omit screens or screen_order.
                    // Fetch the full session so the tab bar matches a page refresh.
                    const order = Array.isArray(session?.screen_order) ? session.screen_order : [];
                    const screens = Array.isArray(session?.screens) ? session.screens : [];
                    if (session?.id && (screens.length === 0 || order.length === 0)) {
                        await this.loadSession(session.id);
                        return;
                    }

                    this.currentSession = session;
                    this.screens = screens;
                    console.log('[DEBUG] currentSession now set to:', this.currentSession?.id);

                    // Build a lookup map for quick screen access
                    this._screenMap = {};
                    for (const screen of this.screens) {
                        this._screenMap[screen.id] = screen;
                    }
                },

                goToHome({ replace = true } = {}) {
                    this.currentSession = null;
                    this.screens = [];
                    this.activeScreenId = null;
                    this._screenMap = {};
                    this.currentConversationUuid = null;
                    this.currentConversationStatus = null;
                    this.currentConversationTitle = null;
                    if (this._messageStore) this._messageStore.clearMessages();
                    this.updateSessionUrl(null, { replace });
                },

                // Get screen by ID
                getScreen(screenId) {
                    return this._screenMap?.[screenId] || this.screens.find(s => s.id === screenId);
                },

                // Resolve panel display name from availablePanels (PanelRegistry source of truth)
                getPanelName(screen) {
                    const slug = screen.panel_slug || screen.panel?.slug;
                    const panelInfo = this.availablePanels?.find(p => p.slug === slug);
                    return panelInfo?.name || screen.panel?.name || screen.panel_slug || 'Panel';
                },

                // Get screen title for display (full title, used for tooltips)
                getScreenTitle(screenId) {
                    const screen = this.getScreen(screenId);
                    if (!screen) return 'Screen';
                    if (screen.type === 'chat') {
                        return screen.conversation?.title || 'Chat';
                    }
                    return this.getPanelName(screen);
                },

                // Get screen tab label for display (short form for tabs)
                getScreenTabLabel(screenId) {
                    const screen = this.getScreen(screenId);
                    if (!screen) return 'Screen';
                    if (screen.type === 'chat') {
                        // Use tab_label if set, otherwise show chat number
                        const tabLabel = screen.conversation?.tab_label;
                        if (tabLabel && tabLabel.trim()) {
                            return tabLabel;
                        }
                        // Default: show chat number with dot (e.g., "1." or "3.")
                        return (screen.chat_number || '?') + '.';
                    }
                    // For panels, use the full name (they're typically short already)
                    return this.getPanelName(screen);
                },

                // Get screen type icon class
                getScreenIcon(screenId) {
                    const screen = this.getScreen(screenId);
                    if (!screen) return 'fa-solid fa-square';
                    if (screen.type === 'panel') {
                        // Look up panel's custom icon from availablePanels (system panels have custom icons)
                        const panelSlug = screen.panel_slug || screen.panel?.slug;
                        const panelInfo = this.availablePanels?.find(p => p.slug === panelSlug);
                        // If panels haven't loaded yet (API failure), trigger a background retry
                        if (!panelInfo && this.availablePanels.length === 0 && !this._panelsFetchPending) {
                            this._panelsFetchPending = true;
                            this.fetchAvailablePanels().finally(() => { this._panelsFetchPending = false; });
                        }
                        return panelInfo?.icon || 'fa-solid fa-table-columns';
                    }
                    // Chat screen: show status icon
                    return this.getStatusIconClass(this.getConversationStatus(screenId));
                },

                // Get screen type color class (badge background color)
                getScreenTypeColor(screenId) {
                    const screen = this.getScreen(screenId);
                    if (!screen) return 'bg-gray-600';
                    if (screen.type === 'panel') return 'bg-purple-600';
                    // Chat screen: show status badge color
                    return this.getStatusColorClass(this.getConversationStatus(screenId));
                },

                // Find the adjacent screen (prefer left, fallback to right)
                // Used when closing/archiving a screen to focus the nearest neighbor
                findAdjacentScreenId(screenId) {
                    const order = this.visibleScreenOrder;
                    const index = order.indexOf(screenId);
                    if (index === -1) return order[0] || null;

                    // Prefer the screen to the left
                    if (index > 0) return order[index - 1];
                    // Fallback to the screen to the right
                    if (index < order.length - 1) return order[index + 1];
                    // No other screens
                    return null;
                },

                // Activate a screen (switch to it)
                async activateScreen(screenId) {
                    const screen = this.getScreen(screenId);
                    if (!screen) return;

                    // If clicking the already active screen, do nothing
                    if (this.activeScreenId === screenId) return;

                    // Update local state first
                    this.activeScreenId = screenId;

                    // Update server state (sets last_active_screen_id on session)
                    try {
                        await fetch(`/api/screens/${screenId}/activate`, { method: 'POST' });
                    } catch (err) {
                        console.error('Failed to activate screen:', err);
                    }

                    // For chat screens, load the conversation content
                    if (screen.type === 'chat' && screen.conversation_id) {
                        const convUuid = screen.conversation?.uuid;
                        if (convUuid) {
                            await this.loadConversationForScreen(convUuid);
                        }
                    }
                    // For panel screens, load panel content
                    if (screen.type === 'panel' && screen.panel_id) {
                        await this.loadPanelContent(screen.panel_id);
                    }
                },

                // Load panel content from server
                // Track currently loaded panel to avoid unnecessary reloads
                _loadedPanelStateId: null,
                _panelLoadToken: 0,

                async loadPanelContent(panelStateId, force = false) {
                    // Skip reload if already loaded and not forced
                    if (!force && this._loadedPanelStateId === panelStateId && this.panelContent) {
                        return;
                    }

                    this.loadingPanel = true;
                    // Generate unique token to guard against stale loads from rapid switching
                    const loadToken = ++this._panelLoadToken;

                    try {
                        const response = await fetch(`/api/panel/${panelStateId}/render`);
                        if (!response.ok) {
                            throw new Error('Failed to load panel');
                        }
                        const content = await response.text();

                        // Discard stale result if a newer load was started
                        if (loadToken !== this._panelLoadToken) return;

                        this.panelContent = content;
                        this._loadedPanelStateId = panelStateId;

                        // Double-buffer: load into hidden iframe, then swap visibility
                        const inactiveBuffer = this.activeIframeBuffer === 'A' ? 'B' : 'A';
                        const inactiveIframe = this.$refs[`iframe${inactiveBuffer}`];
                        const activeIframe = this.$refs[`iframe${this.activeIframeBuffer}`];

                        if (inactiveIframe) {
                            // Create a promise that resolves when the iframe loads (with 30s timeout)
                            const loadPromise = new Promise((resolve) => {
                                const onLoad = () => {
                                    inactiveIframe.removeEventListener('load', onLoad);
                                    resolve('loaded');
                                };
                                inactiveIframe.addEventListener('load', onLoad);
                                inactiveIframe.srcdoc = content;
                            });
                            const timeoutPromise = new Promise((resolve) => {
                                setTimeout(() => resolve('timeout'), 30000);
                            });
                            await Promise.race([loadPromise, timeoutPromise]);

                            // Discard if a newer load was started during iframe load
                            if (loadToken !== this._panelLoadToken) return;

                            // Swap visibility instantly
                            this.activeIframeBuffer = inactiveBuffer;

                            // Clear the now-hidden iframe to free resources
                            if (activeIframe) {
                                activeIframe.srcdoc = '';
                            }
                        }
                    } catch (err) {
                        // Discard stale error if a newer load was started
                        if (loadToken !== this._panelLoadToken) return;

                        console.error('Failed to load panel content:', err);
                        this.panelContent = '<div class="p-4 text-red-500">Failed to load panel content</div>';
                        // On error, load directly into current iframe
                        const currentIframe = this.$refs[`iframe${this.activeIframeBuffer}`];
                        if (currentIframe) {
                            currentIframe.srcdoc = this.panelContent;
                        }
                    } finally {
                        // Only clear loading state if this is still the current load
                        if (loadToken === this._panelLoadToken) {
                            this.loadingPanel = false;
                        }
                    }
                },

                // Mobile swipe navigation handlers
                // Check if an element or its parents have horizontal scroll available
                isInHorizontalScrollArea(element) {
                    let el = element;
                    while (el && el !== document.body) {
                        // Check if this element can scroll horizontally
                        if (el.scrollWidth > el.clientWidth) {
                            const style = window.getComputedStyle(el);
                            if (style.overflowX === 'auto' || style.overflowX === 'scroll') {
                                return true;
                            }
                        }
                        el = el.parentElement;
                    }
                    return false;
                },

                handleSwipeStart(e) {
                    // Only enable swipe on mobile and when we have multiple screens
                    if (this.windowWidth >= 768 || this.screens.length <= 1) return;
                    if (e.target.closest('.js-chat-input')) return;

                    // Don't activate swipe if touch started in a horizontally scrollable area
                    if (this.isInHorizontalScrollArea(e.target)) return;

                    this.swipeStartX = e.touches[0].clientX;
                    this.swipeStartY = e.touches[0].clientY;
                    this.swipeCurrentX = this.swipeStartX;
                    this.swipeDeltaX = 0;
                    this.isSwiping = false;
                },

                handleSwipeMove(e) {
                    if (this.windowWidth >= 768 || this.screens.length <= 1) return;
                    if (this.swipeStartX === 0) return;

                    const currentX = e.touches[0].clientX;
                    const currentY = e.touches[0].clientY;
                    const deltaX = currentX - this.swipeStartX;
                    const deltaY = currentY - this.swipeStartY;

                    // Only start swiping if horizontal movement is greater than vertical
                    if (!this.isSwiping) {
                        if (Math.abs(deltaX) > 10 && Math.abs(deltaX) > Math.abs(deltaY)) {
                            this.isSwiping = true;
                        } else if (Math.abs(deltaY) > 10) {
                            // User is scrolling vertically, abort swipe
                            this.swipeStartX = 0;
                            return;
                        }
                    }

                    if (!this.isSwiping) return;

                    // Prevent vertical scrolling while swiping
                    e.preventDefault();

                    const screenOrder = this.visibleScreenOrder;
                    const currentIndex = screenOrder.indexOf(this.activeScreenId);
                    const isAtStart = currentIndex === 0;
                    const isAtEnd = currentIndex === screenOrder.length - 1;

                    // Apply edge resistance when at boundaries
                    let adjustedDelta = deltaX;
                    if ((deltaX > 0 && isAtStart) || (deltaX < 0 && isAtEnd)) {
                        adjustedDelta = deltaX * this.swipeEdgeResistance;
                    }

                    this.swipeDeltaX = adjustedDelta;
                    this.swipeCurrentX = currentX;
                },

                handleSwipeEnd(e) {
                    if (this.windowWidth >= 768 || !this.isSwiping) {
                        this.resetSwipeState();
                        return;
                    }

                    const screenOrder = this.visibleScreenOrder;
                    const currentIndex = screenOrder.indexOf(this.activeScreenId);

                    // Check if swipe exceeded threshold
                    if (Math.abs(this.swipeDeltaX) > this.swipeThreshold) {
                        if (this.swipeDeltaX > 0 && currentIndex > 0) {
                            // Swipe right → previous screen
                            this.activateScreen(screenOrder[currentIndex - 1]);
                        } else if (this.swipeDeltaX < 0 && currentIndex < screenOrder.length - 1) {
                            // Swipe left → next screen
                            this.activateScreen(screenOrder[currentIndex + 1]);
                        }
                    }

                    this.resetSwipeState();
                },

                resetSwipeState() {
                    this.swipeStartX = 0;
                    this.swipeStartY = 0;
                    this.swipeCurrentX = 0;
                    this.swipeDeltaX = 0;
                    this.isSwiping = false;
                },

                // Panel iframe swipe message handler
                // Panels render in iframes, so touch events don't bubble to parent.
                // The panel wrapper injects a script that posts messages to parent.
                initPanelSwipeListener() {
                    window.addEventListener('message', (event) => {
                        // Validate message source identifier
                        if (!event.data || event.data.source !== 'pocketdev-panel-swipe') {
                            return;
                        }

                        // Validate event.source is from our panel iframes (defense-in-depth)
                        // Note: We cannot validate event.origin because srcdoc iframes with
                        // sandbox="allow-same-origin" send event.origin="null", not the parent origin
                        const panelIframes = [
                            this.$refs.iframeA?.contentWindow,
                            this.$refs.iframeB?.contentWindow
                        ].filter(Boolean);
                        if (!panelIframes.includes(event.source)) {
                            return;
                        }

                        // Only process if we're viewing a panel AND on mobile
                        if (!this.isActiveScreenPanel || this.windowWidth >= 768) {
                            return;
                        }

                        // Need multiple screens to swipe between
                        if (this.screens.length <= 1) {
                            return;
                        }

                        const { type, ...data } = event.data;

                        switch (type) {
                            case 'touchstart':
                                this.handlePanelSwipeStart(data);
                                break;
                            case 'touchmove':
                                this.handlePanelSwipeMove(data);
                                break;
                            case 'touchend':
                                this.handlePanelSwipeEnd(data);
                                break;
                            case 'touchcancel':
                                this.resetSwipeState();
                                break;
                        }
                    });
                },

                handlePanelSwipeStart(data) {
                    // If touch started in horizontal scroll area (code block, table), don't capture
                    if (data.isInScrollArea) {
                        return;
                    }

                    this.swipeStartX = data.clientX;
                    this.swipeStartY = data.clientY;
                    this.swipeCurrentX = data.clientX;
                    this.swipeDeltaX = 0;
                    this.isSwiping = false;
                },

                handlePanelSwipeMove(data) {
                    // If in scroll area, let the panel handle the scroll
                    if (data.isInScrollArea) {
                        return;
                    }

                    if (this.swipeStartX === 0) return;

                    // Wait until direction is determined
                    if (!data.determinedDirection) return;

                    // If vertical scroll, abort swipe
                    if (!data.isHorizontal) {
                        this.swipeStartX = 0;
                        return;
                    }

                    // Start swiping
                    if (!this.isSwiping) {
                        this.isSwiping = true;
                    }

                    const screenOrder = this.visibleScreenOrder;
                    const currentIndex = screenOrder.indexOf(this.activeScreenId);
                    const isAtStart = currentIndex === 0;
                    const isAtEnd = currentIndex === screenOrder.length - 1;

                    // Apply edge resistance at boundaries
                    let adjustedDelta = data.deltaX;
                    if ((data.deltaX > 0 && isAtStart) || (data.deltaX < 0 && isAtEnd)) {
                        adjustedDelta = data.deltaX * this.swipeEdgeResistance;
                    }

                    this.swipeDeltaX = adjustedDelta;
                    this.swipeCurrentX = data.clientX;
                },

                handlePanelSwipeEnd(data) {
                    if (!this.isSwiping) {
                        this.resetSwipeState();
                        return;
                    }

                    const screenOrder = this.visibleScreenOrder;
                    const currentIndex = screenOrder.indexOf(this.activeScreenId);

                    // Check if swipe exceeded threshold
                    if (Math.abs(this.swipeDeltaX) > this.swipeThreshold) {
                        if (this.swipeDeltaX > 0 && currentIndex > 0) {
                            // Swipe right → previous screen
                            this.activateScreen(screenOrder[currentIndex - 1]);
                        } else if (this.swipeDeltaX < 0 && currentIndex < screenOrder.length - 1) {
                            // Swipe left → next screen
                            this.activateScreen(screenOrder[currentIndex + 1]);
                        }
                    }

                    this.resetSwipeState();
                },

                // Close/remove a screen
                async closeScreen(screenId) {
                    if (this.screens.length <= 1) return; // Don't close last screen

                    const screen = this.getScreen(screenId);
                    if (!screen) return;

                    // Find adjacent screen BEFORE removing from order
                    const adjacentScreenId = (this.activeScreenId === screenId)
                        ? this.findAdjacentScreenId(screenId)
                        : null;

                    try {
                        await fetch(`/api/screens/${screenId}`, { method: 'DELETE' });

                        // Clear loaded panel cache if closing the currently loaded panel
                        if (screen.type === 'panel' && screen.panel_id === this._loadedPanelStateId) {
                            this._loadedPanelStateId = null;
                            this.panelContent = '';
                        }

                        // Remove from local state
                        this.screens = this.screens.filter(s => s.id !== screenId);
                        if (this.currentSession?.screen_order) {
                            this.currentSession.screen_order = this.currentSession.screen_order.filter(id => id !== screenId);
                        }
                        delete this._screenMap[screenId];

                        // If we closed the active screen, switch to adjacent (prefer left)
                        if (adjacentScreenId) {
                            await this.activateScreen(adjacentScreenId);
                        }
                    } catch (err) {
                        console.error('Failed to close screen:', err);
                        this.showError('Failed to close screen');
                    }
                },

                // Add a new chat screen
                async addChatScreen(agentId = null) {
                    // If no session exists yet, create one first
                    if (!this.currentSession) {
                        try {
                            const response = await fetch('/api/sessions', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({
                                    name: 'New Session',
                                    workspace_id: this.currentWorkspaceId
                                })
                            });
                            if (!response.ok) throw new Error('Failed to create session');
                            const session = await response.json();
                            this.currentSession = session;
                            this.sessions.unshift(session);
                            this.screens = session.screens || [];
                            this._screenMap = {};
                            for (const screen of this.screens) {
                                this._screenMap[screen.id] = screen;
                            }
                            console.log('[DEBUG] Created new session for chat:', session.id);
                        } catch (err) {
                            console.error('Failed to create session for chat:', err);
                            this.showError('Failed to create session');
                            return;
                        }
                    }

                    try {
                        // Prefer the agent the user picked; otherwise the workspace default
                        const defaultAgent = (agentId && this.agents.find(a => a.id === agentId))
                            || this.agents.find(a => a.is_default)
                            || this.agents[0];

                        const response = await fetch(`/api/sessions/${this.currentSession.id}/screens/chat`, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({
                                activate: true,
                                agent_id: defaultAgent?.id || null
                            })
                        });

                        if (!response.ok) throw new Error('Failed to create chat screen');

                        const screen = await response.json();
                        this.screens.push(screen);
                        this._screenMap[screen.id] = screen;
                        this.currentSession.screen_order = [...(this.currentSession.screen_order || []), screen.id];
                        this.activeScreenId = screen.id;

                        // Load the new conversation
                        if (screen.conversation?.uuid) {
                            await this.loadConversation(screen.conversation.uuid);

                            // Fallback: ensure conversation is set even if loadConversation returned early
                            // This handles race conditions where _loadingConversationUuid changed
                            // Note: URL is session-based, so we don't update it when switching screens
                            if (this.currentConversationUuid !== screen.conversation.uuid) {
                                this.currentConversationUuid = screen.conversation.uuid;
                            }
                        }

                        // Dispatch event to scroll tabs
                        this.$dispatch('screen-added');
                    } catch (err) {
                        console.error('Failed to add chat screen:', err);
                        this.showError('Failed to add new chat');
                    }
                },

                // Add a new panel screen
                async addPanelScreen(panelSlug) {
                    // If no session exists yet, create one first
                    if (!this.currentSession) {
                        try {
                            const response = await fetch('/api/sessions', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({
                                    name: 'New Session',
                                    workspace_id: this.currentWorkspaceId
                                })
                            });
                            if (!response.ok) throw new Error('Failed to create session');
                            const session = await response.json();
                            this.currentSession = session;
                            this.sessions.unshift(session);
                            this.screens = session.screens || [];
                            this._screenMap = {};
                            for (const screen of this.screens) {
                                this._screenMap[screen.id] = screen;
                            }
                            console.log('[DEBUG] Created new session for panel:', session.id);
                        } catch (err) {
                            console.error('Failed to create session for panel:', err);
                            this.showError('Failed to create session');
                            return;
                        }
                    }

                    try {
                        // Pass workspace path/id for panels that use it (no fallback — let backend decide)
                        const panelParams = {};
                        if (['file-explorer', 'git-status'].includes(panelSlug)) {
                            const workspacePath = this.currentWorkspace?.working_directory_path;
                            if (workspacePath) {
                                panelParams.path = workspacePath;
                            }
                        }
                        if (panelSlug === 'server-manager' && this.currentWorkspaceId) {
                            panelParams.workspace_id = this.currentWorkspaceId;
                        }

                        const response = await fetch(`/api/sessions/${this.currentSession.id}/screens/panel`, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({
                                panel_slug: panelSlug,
                                parameters: Object.keys(panelParams).length > 0 ? panelParams : undefined,
                                activate: true,
                            })
                        });

                        if (!response.ok) {
                            const errorText = await response.text();
                            console.error('Panel creation failed:', response.status, errorText);
                            throw new Error('Failed to create panel screen');
                        }

                        const data = await response.json();
                        console.log('[DEBUG] Panel screen created:', data);
                        const screen = data.screen;
                        // Store panel info in screen for tab display
                        if (data.panel) {
                            screen.panel = data.panel;
                        }
                        this.screens.push(screen);
                        this._screenMap[screen.id] = screen;
                        this.currentSession.screen_order = [...(this.currentSession.screen_order || []), screen.id];
                        this.activeScreenId = screen.id;
                        console.log('[DEBUG] Active screen set:', screen.id, 'type:', screen.type, 'panel_id:', screen.panel_id);
                        console.log('[DEBUG] isActiveScreenPanel:', this.isActiveScreenPanel);

                        // Load panel content
                        if (screen.panel_id) {
                            console.log('[DEBUG] Loading panel content for:', screen.panel_id);
                            await this.loadPanelContent(screen.panel_id);
                            console.log('[DEBUG] Panel content loaded, length:', this.panelContent?.length);
                        } else {
                            console.warn('[DEBUG] No panel_id on screen:', screen);
                        }

                        // Dispatch event to scroll tabs
                        this.$dispatch('screen-added');
                    } catch (err) {
                        console.error('Failed to add panel screen:', err);
                        this.showError('Failed to add panel');
                    }
                },

                // Scroll to the active tab in the tabs container
                scrollToActiveTab() {
                    const container = this.$refs.screenTabsContainer;
                    if (!container) return;
                    const activeTab = container.querySelector(`button[class*="bg-gray-700"]`);
                    if (activeTab) {
                        activeTab.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' });
                    }
                },

                // Drag-and-drop handlers for screen tab reordering
                handleDragStart(event, screenId) {
                    this.draggedScreenId = screenId;
                    event.dataTransfer.effectAllowed = 'move';
                    event.dataTransfer.setData('text/plain', screenId);
                    // Add a slight delay to allow the drag image to form before adding styling
                    setTimeout(() => {
                        if (event.target) {
                            event.target.closest('[data-screen-tab]')?.classList.add('opacity-50');
                        }
                    }, 0);
                },

                handleDragOver(event, screenId) {
                    if (!this.draggedScreenId || this.draggedScreenId === screenId) {
                        this.dragOverScreenId = null;
                        this.dragDropPosition = null;
                        return;
                    }

                    event.preventDefault();
                    event.dataTransfer.dropEffect = 'move';

                    // Determine if dropping before or after based on mouse position
                    const rect = event.currentTarget.getBoundingClientRect();
                    const midpoint = rect.left + rect.width / 2;
                    this.dragOverScreenId = screenId;
                    this.dragDropPosition = event.clientX < midpoint ? 'before' : 'after';
                },

                handleDragLeave(event) {
                    // Only clear if we're leaving the tab entirely (not entering a child)
                    if (!event.currentTarget.contains(event.relatedTarget)) {
                        this.dragOverScreenId = null;
                        this.dragDropPosition = null;
                    }
                },

                handleDrop(event, targetScreenId) {
                    event.preventDefault();

                    if (!this.draggedScreenId || this.draggedScreenId === targetScreenId) {
                        this.resetDragState();
                        return;
                    }

                    const currentOrder = [...(this.currentSession?.screen_order || [])];
                    const draggedIndex = currentOrder.indexOf(this.draggedScreenId);
                    const targetIndex = currentOrder.indexOf(targetScreenId);

                    if (draggedIndex === -1 || targetIndex === -1) {
                        this.resetDragState();
                        return;
                    }

                    // Remove dragged item from current position
                    currentOrder.splice(draggedIndex, 1);

                    // Calculate new position
                    let newIndex = currentOrder.indexOf(targetScreenId);
                    if (this.dragDropPosition === 'after') {
                        newIndex += 1;
                    }

                    // Insert at new position
                    currentOrder.splice(newIndex, 0, this.draggedScreenId);

                    // Reorder screens
                    this.reorderScreens(currentOrder);
                    this.resetDragState();
                },

                handleDragEnd(event) {
                    // Remove styling from dragged element
                    event.target.closest('[data-screen-tab]')?.classList.remove('opacity-50');
                    this.resetDragState();
                },

                resetDragState() {
                    this.draggedScreenId = null;
                    this.dragOverScreenId = null;
                    this.dragDropPosition = null;
                },

                // Persist screen order to server
                async reorderScreens(newOrder) {
                    if (!this.currentSession) return;

                    // Update local state immediately for responsiveness
                    this.currentSession.screen_order = newOrder;

                    try {
                        // Persist to server
                        const response = await fetch(`/api/sessions/${this.currentSession.id}/screens/reorder`, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ screen_order: newOrder })
                        });

                        if (!response.ok) {
                            throw new Error('Failed to reorder screens');
                        }
                    } catch (err) {
                        console.error('Failed to reorder screens:', err);
                        // Optionally: revert local state or show error
                        this.showError('Failed to save screen order');
                    }
                },

                // Fetch available panels
                async fetchAvailablePanels() {
                    try {
                        const response = await fetch('/api/panels');
                        if (response.ok) {
                            this.availablePanels = await response.json();
                        }
                    } catch (err) {
                        console.error('Failed to fetch panels:', err);
                    }
                },

                // Save session layout as workspace default template
                async saveSessionAsDefault(session) {
                    if (!session?.id) return;

                    try {
                        const response = await fetch(`/api/sessions/${session.id}/save-as-default`, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                        });

                        if (!response.ok) throw new Error('Failed to save as default');

                        const data = await response.json();
                        this.workspaceHasDefaultTemplate = true;
                        this.showToast('Session layout saved as default template');
                        this.sessionMenuId = null;
                    } catch (err) {
                        console.error('Failed to save session as default:', err);
                        this.showError('Failed to save session as default template');
                    }
                },

                // Clear the workspace default session template
                async clearDefaultTemplate() {
                    if (!this.currentSession?.id) return;

                    try {
                        const response = await fetch(`/api/sessions/${this.currentSession.id}/clear-default`, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                        });

                        if (!response.ok) throw new Error('Failed to clear default');

                        this.workspaceHasDefaultTemplate = false;
                        this.showToast('Default template cleared');
                        this.sessionMenuId = null;
                    } catch (err) {
                        console.error('Failed to clear default template:', err);
                        this.showError('Failed to clear default template');
                    }
                },

                // Show a toast notification
                showToast(message) {
                    this.toastMessage = message;
                    this.toastVisible = true;
                    setTimeout(() => {
                        this.toastVisible = false;
                    }, 3000);
                },

                // Find the next session by position (below first, then above as fallback)
                // Used when archiving/deleting to select the session "below" in the sidebar
                findNextSessionByPosition(excludeSessionId, options = {}) {
                    const { excludeArchived = true, sessionsArray = null } = options;
                    const sessions = sessionsArray || this.filteredSessions;

                    // Find current index
                    const currentIndex = sessions.findIndex(s => s.id === excludeSessionId);
                    if (currentIndex === -1) return null;

                    // Look below first (older sessions - higher index since sorted by updated_at DESC)
                    for (let i = currentIndex + 1; i < sessions.length; i++) {
                        const s = sessions[i];
                        if (excludeArchived && s.is_archived) continue;
                        return s;
                    }

                    // Fallback: look above (newer sessions - lower index)
                    for (let i = currentIndex - 1; i >= 0; i--) {
                        const s = sessions[i];
                        if (s.id === excludeSessionId) continue;
                        if (excludeArchived && s.is_archived) continue;
                        return s;
                    }

                    return null;
                },

                // Archive a session
                async archiveSession(sessionId) {
                    if (!sessionId) return;

                    try {
                        const response = await fetch(`/api/sessions/${sessionId}/archive`, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                        });

                        if (!response.ok) throw new Error('Failed to archive session');

                        // Find next session BEFORE modifying array (to preserve position calculation)
                        const wasCurrentSession = this.currentSession?.id === sessionId;
                        const nextSession = wasCurrentSession
                            ? this.findNextSessionByPosition(sessionId, { excludeArchived: true })
                            : null;

                        // Update local state - modify sessions array (filteredSessions is a computed getter)
                        const session = this.sessions.find(s => s.id === sessionId);
                        if (session) {
                            session.is_archived = true;
                        }

                        // If not showing archived, remove from list
                        if (!this.showArchivedSessions) {
                            this.sessions = this.sessions.filter(s => s.id !== sessionId);
                        }

                        // If this was the current session, load the next one below (older) or create new
                        if (wasCurrentSession) {
                            if (nextSession) {
                                await this.loadSession(nextSession.id);
                            } else {
                                await this.newSession();
                            }
                        }

                        this.showToast('Session archived');
                        this.sessionMenuId = null;
                    } catch (err) {
                        console.error('Failed to archive session:', err);
                        this.showError('Failed to archive session');
                    }
                },

                // Restore a session from archive
                async restoreSession(sessionId) {
                    if (!sessionId) return;

                    try {
                        const response = await fetch(`/api/sessions/${sessionId}/restore`, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                        });

                        if (!response.ok) throw new Error('Failed to restore session');

                        // Update local state - modify sessions array (filteredSessions is a computed getter)
                        const session = this.sessions.find(s => s.id === sessionId);
                        if (session) {
                            session.is_archived = false;
                        }

                        this.showToast('Session restored');
                        this.sessionMenuId = null;
                    } catch (err) {
                        console.error('Failed to restore session:', err);
                        this.showError('Failed to restore session');
                    }
                },

                // Delete a session (with confirmation)
                async deleteSession(sessionId) {
                    if (!sessionId) return;

                    const session = this.sessions.find(s => s.id === sessionId);
                    const sessionName = session?.name || 'this session';

                    if (!confirm(`Delete "${sessionName}"? This will permanently remove the session and all its tabs. Conversations inside will be archived, not deleted.`)) {
                        this.sessionMenuId = null;
                        return;
                    }

                    try {
                        const response = await fetch(`/api/sessions/${sessionId}`, {
                            method: 'DELETE',
                            headers: { 'Content-Type': 'application/json' },
                        });

                        if (!response.ok) throw new Error('Failed to delete session');

                        // Find next session BEFORE removing (to preserve position calculation)
                        const wasCurrentSession = this.currentSession?.id === sessionId;
                        const nextSession = wasCurrentSession
                            ? this.findNextSessionByPosition(sessionId, { excludeArchived: true })
                            : null;

                        // Remove from local list - modify sessions array (filteredSessions is a computed getter)
                        this.sessions = this.sessions.filter(s => s.id !== sessionId);

                        // If this was the current session, load the next one below (older) or create new
                        if (wasCurrentSession) {
                            if (nextSession) {
                                await this.loadSession(nextSession.id);
                            } else {
                                await this.newSession();
                            }
                        }

                        this.showToast('Session deleted');
                        this.sessionMenuId = null;
                    } catch (err) {
                        console.error('Failed to delete session:', err);
                        this.showError('Failed to delete session');
                    }
                },

                // Open session context menu
                openSessionMenu(event, session) {
                    event.stopPropagation();
                    const rect = event.currentTarget.getBoundingClientRect();
                    this.sessionMenuPos = {
                        top: rect.bottom + 4,
                        left: rect.left,
                        right: rect.right
                    };
                    this.sessionMenuId = session.id;
                },

                // Close session context menu
                closeSessionMenu() {
                    this.sessionMenuId = null;
                },

                // Open restore chat modal and fetch archived conversations
                async openRestoreChatModal() {
                    if (!this.currentSession?.id) return;

                    this.showRestoreChatModal = true;
                    this.loadingArchivedConversations = true;
                    this.archivedConversations = [];

                    try {
                        const response = await fetch(`/api/sessions/${this.currentSession.id}/archived-conversations`);
                        if (!response.ok) throw new Error('Failed to fetch archived conversations');

                        const data = await response.json();
                        this.archivedConversations = data.conversations || [];
                    } catch (err) {
                        console.error('Failed to fetch archived conversations:', err);
                        this.showError('Failed to load archived conversations');
                    } finally {
                        this.loadingArchivedConversations = false;
                    }
                },

                // Close restore chat modal
                closeRestoreChatModal() {
                    this.showRestoreChatModal = false;
                    this.archivedConversations = [];
                },

                // Restore an archived conversation (unarchive it)
                async restoreArchivedConversation(conversationId) {
                    if (!conversationId) return;

                    try {
                        const response = await fetch(`/api/conversations/${conversationId}/unarchive`, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                        });

                        if (!response.ok) {
                            throw new Error(`HTTP ${response.status}`);
                        }

                        // Remove from archived list
                        this.archivedConversations = this.archivedConversations.filter(c => c.id !== conversationId);

                        // Reload the session to show the restored conversation in tabs
                        await this.loadSession(this.currentSession.id);

                        this.showToast('Conversation restored');

                        // Close modal if no more archived conversations
                        if (this.archivedConversations.length === 0) {
                            this.closeRestoreChatModal();
                        }
                    } catch (err) {
                        console.error('Failed to restore conversation:', err);
                        this.showError('Failed to restore conversation');
                    }
                },

                // Check if current session has archived conversations (for showing/hiding menu item)
                get hasArchivedConversations() {
                    // This is populated when session is loaded - check screens for archived conversations
                    return this.screens.some(s => s.type === 'chat' && s.conversation?.status === 'archived');
                },

                // ===== Panel State Sync =====

                // Store for debounce timers per panel
                _panelSyncTimers: {},

                /**
                 * Sync panel state to server with debouncing.
                 * Call this from panel templates when state changes.
                 *
                 * Usage in panel Blade template:
                 *   <div x-data="{ expanded: [], ... }"
                 *        x-effect="$root.syncPanelState('@{{ $panelState->id }}', { expanded })">
                 *
                 * @param {string} panelStateId - The UUID of the panel state
                 * @param {object} state - The state object to sync
                 * @param {boolean} merge - If true, merge with existing state; otherwise replace
                 */
                syncPanelState(panelStateId, state, merge = true) {
                    // Clear any existing timer for this panel
                    if (this._panelSyncTimers[panelStateId]) {
                        clearTimeout(this._panelSyncTimers[panelStateId]);
                    }

                    // Set a new debounced sync (500ms delay)
                    this._panelSyncTimers[panelStateId] = setTimeout(async () => {
                        try {
                            const response = await fetch(`/api/panel/${panelStateId}/state`, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({ state, merge })
                            });

                            if (!response.ok) {
                                console.warn('Failed to sync panel state:', response.status);
                            }
                        } catch (err) {
                            console.error('Error syncing panel state:', err);
                        }
                    }, 500);
                },

                /**
                 * Immediately sync panel state (no debounce).
                 * Use for critical state changes like before navigation.
                 */
                async syncPanelStateImmediate(panelStateId, state, merge = true) {
                    // Clear any pending debounced sync
                    if (this._panelSyncTimers[panelStateId]) {
                        clearTimeout(this._panelSyncTimers[panelStateId]);
                        delete this._panelSyncTimers[panelStateId];
                    }

                    try {
                        const response = await fetch(`/api/panel/${panelStateId}/state`, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ state, merge })
                        });

                        if (!response.ok) {
                            console.warn('Failed to sync panel state:', response.status);
                        }
                    } catch (err) {
                        console.error('Error syncing panel state:', err);
                    }
                },

                // ===== End Sessions & Screens =====

                // ===== Stream Methods (Sprint 3: delegate to _streamStore) =====

                // Check for active stream and reconnect if found
                async checkAndReconnectStream(uuid) {
                    return this._streamStore?.checkAndReconnectStream(uuid);
                },

                // ===== Message Methods (Sprint 3: delegate to _messageStore) =====

                /**
                 * Build /api/conversations/{uuid} URL with history windowing params.
                 */
                buildConversationShowUrl(uuid, {
                    includeSessionScreens = false,
                    aroundTurn = null,
                    beforeTurn = null,
                    turns = null,
                } = {}) {
                    const params = new URLSearchParams();
                    params.set('turns', String(turns ?? this.recentTurnsLimit ?? 5));
                    if (includeSessionScreens) {
                        params.set('include_session_screens', '1');
                    }
                    if (aroundTurn !== null && aroundTurn !== undefined) {
                        params.set('around_turn', String(aroundTurn));
                    }
                    if (beforeTurn !== null && beforeTurn !== undefined) {
                        params.set('before_turn', String(beforeTurn));
                    }
                    return `/api/conversations/${uuid}?${params.toString()}`;
                },

                applyConversationTotals(data) {
                    const totals = data?.totals;
                    if (!totals) {
                        // Fallback: sum only the loaded window
                        this.inputTokens = 0;
                        this.outputTokens = 0;
                        this.cacheCreationTokens = 0;
                        this.cacheReadTokens = 0;
                        this.sessionCost = 0;
                        for (const msg of (data?.conversation?.messages || [])) {
                            this.inputTokens += msg.input_tokens || 0;
                            this.outputTokens += msg.output_tokens || 0;
                            this.cacheCreationTokens += msg.cache_creation_tokens || 0;
                            this.cacheReadTokens += msg.cache_read_tokens || 0;
                            if (msg.cost) this.sessionCost += msg.cost;
                        }
                        this.totalTokens = this.inputTokens + this.outputTokens;
                        return;
                    }

                    this.inputTokens = totals.input_tokens || 0;
                    this.outputTokens = totals.output_tokens || 0;
                    this.cacheCreationTokens = totals.cache_creation_tokens || 0;
                    this.cacheReadTokens = totals.cache_read_tokens || 0;
                    this.sessionCost = totals.cost || 0;
                    this.totalTokens = this.inputTokens + this.outputTokens;
                },

                applyMessagesMeta(data) {
                    const meta = data?.messages_meta;
                    this.hasMoreMessages = !!meta?.has_more;
                    this.oldestLoadedTurn = meta?.oldest_loaded_turn ?? null;
                },

                /**
                 * Prefetch older turns and prepend them while preserving scroll position.
                 */
                async loadEarlierMessages() {
                    if (!this.currentConversationUuid || !this.hasMoreMessages || this.loadingEarlierMessages) {
                        return;
                    }
                    if (this.oldestLoadedTurn === null || this.oldestLoadedTurn === undefined) {
                        return;
                    }

                    this.loadingEarlierMessages = true;
                    const container = document.getElementById('messages');
                    const prevHeight = container?.scrollHeight || 0;
                    const prevTop = container?.scrollTop || 0;

                    try {
                        const response = await fetch(this.buildConversationShowUrl(this.currentConversationUuid, {
                            beforeTurn: this.oldestLoadedTurn,
                        }));
                        if (!response.ok) throw new Error(`HTTP ${response.status}`);
                        const data = await response.json();
                        const older = data.conversation?.messages || [];
                        if (older.length === 0) {
                            this.applyMessagesMeta(data);
                            return;
                        }

                        const uiMessages = this._messageStore?._convertAllDbMessages(older) || [];
                        this._messageStore.prependMessages(uiMessages);
                        this.applyMessagesMeta(data);

                        await this.$nextTick();
                        if (container) {
                            container.scrollTop = prevTop + (container.scrollHeight - prevHeight);
                        }
                    } catch (err) {
                        console.error('Failed to load earlier messages:', err);
                        this.showError('Failed to load earlier messages');
                    } finally {
                        this.loadingEarlierMessages = false;
                    }
                },

                /**
                 * Progressive message loading - delegates to messageStore
                 */
                async loadMessagesProgressively(dbMessages, targetTurn = null, loadUuid = null) {
                    const result = await this._loadMessagesFromStore(dbMessages, targetTurn, loadUuid);
                    this.restorePendingUserMessages(loadUuid || this.currentConversationUuid);
                    return result;
                },

                rememberPendingUserMessage(uuid, content) {
                    if (!uuid || !content) return;
                    const list = (this._pendingUserMessages[uuid] || []).filter(p => Date.now() - p.at < 10 * 60 * 1000);
                    list.push({ content, at: Date.now() });
                    this._pendingUserMessages[uuid] = list;
                },

                // After a reload from the DB: put back sent messages the server has not saved yet
                restorePendingUserMessages(uuid) {
                    const pending = this._pendingUserMessages[uuid];
                    if (!uuid || !pending?.length || uuid !== this.currentConversationUuid) return;
                    const norm = (t) => String(t || '').trim();
                    const stillPending = [];
                    for (const p of pending) {
                        if (Date.now() - p.at > 10 * 60 * 1000) continue; // give up after 10 minutes
                        const saved = this.messages.some(m => m.role === 'user'
                            && norm(m.content) === norm(p.content)
                            && (!m.timestamp || new Date(m.timestamp).getTime() >= p.at - 120000));
                        if (saved) continue;
                        stillPending.push(p);
                        this.messages.push({
                            id: 'msg-pending-' + p.at,
                            role: 'user',
                            content: p.content,
                            timestamp: new Date(p.at).toISOString(),
                            collapsed: false,
                        });
                    }
                    if (stillPending.length) {
                        this._pendingUserMessages[uuid] = stillPending;
                    } else {
                        delete this._pendingUserMessages[uuid];
                    }
                },

                async _loadMessagesFromStore(dbMessages, targetTurn = null, loadUuid = null) {
                    return this._messageStore?.loadMessagesProgressively(dbMessages, targetTurn, loadUuid, {
                        getCurrentUuid: () => this.currentConversationUuid,
                        nextTick: (fn) => this.$nextTick(fn),
                        scrollToTurn: (turn) => this.scrollToTurn(turn),
                        scrollToBottom: () => this.scrollToBottom(),
                        setLoadingConversation: (val) => {
                            this.loadingConversation = val;
                            if (!val) this._loadingConversationUuid = null;
                        }
                    });
                },

                /**
                 * Converts a DB message to UI format - delegates to messageStore
                 */
                convertDbMessageToUi(dbMsg, pendingToolResults = null) {
                    return this._messageStore?.convertDbMessageToUi(dbMsg, pendingToolResults) ?? [];
                },

                /**
                 * Add message from DB format - delegates to messageStore
                 * (retained for backwards compatibility, uses convertDbMessageToUi internally)
                 */
                addMessageFromDb(dbMsg) {
                    const converted = this.convertDbMessageToUi(dbMsg);
                    for (const msg of converted) {
                        this.messages.push(msg);
                    }
                },

                persistSessionUi(sessionId = this.currentSession?.id) {
                    if (!sessionId) return;
                    this.sessionUiState = {
                        ...this.sessionUiState,
                        [sessionId]: { prompt: this.prompt || '' },
                    };
                    try {
                        sessionStorage.setItem('pocketdev_session_ui', JSON.stringify(this.sessionUiState));
                    } catch (e) {
                        // sessionStorage might be unavailable
                    }
                },

                restoreSessionUi(sessionId) {
                    this.prompt = this.sessionUiState[sessionId]?.prompt || '';
                },

                activeChatConversationUuid() {
                    const screen = this.getScreen(this.activeScreenId);
                    if (screen?.type === 'chat' && screen.conversation?.uuid) {
                        return screen.conversation.uuid;
                    }
                    return this.currentConversationUuid;
                },

                bindToActiveChatConversation() {
                    const uuid = this.activeChatConversationUuid();
                    if (uuid) {
                        this.currentConversationUuid = uuid;
                    }
                },

                async syncFollowUpsFromServer(uuid = null) {
                    uuid = uuid || this.currentConversationUuid;
                    if (!uuid) return;
                    try {
                        const response = await fetch(`/api/conversations/${uuid}/follow-ups`);
                        const data = await response.json();
                        this.setFollowUpsFor(uuid, Array.isArray(data.queue) ? data.queue : []);
                    } catch (e) {
                        this.setFollowUpsFor(uuid, []);
                    }
                },

                async sendMessage() {
                    const attachments = Alpine.store('attachments');

                    // Always send to this session's active chat, never a stale UUID from another session
                    this.bindToActiveChatConversation();

                    // Allow sending if there's text OR files OR active skill
                    if (!this.prompt.trim() && !attachments.hasFiles && !this.activeSkill && this.queuedFollowUps.length === 0) return;
                    if (this.isStreaming && !this.canQueueFollowUp) {
                        this.showError('Wait for the current response to finish, or tap Stop.');
                        return;
                    }

                    // Block sending while conversation is being loaded (prevents race conditions)
                    if (this.loadingConversation) {
                        this.showError('Please wait for the conversation to load');
                        return;
                    }

                    // Block unmatched /commands - if prompt starts with / but no skill is active
                    // Built-in commands that bypass the skill system — provider-aware
                    // claude_code supports a wider set of native CLI commands; other providers get none
                    const activeProvider = this.conversationProvider || this.provider;
                    const builtInCommands = activeProvider === 'claude_code'
                        ? ['compact', 'clear', 'help', 'review', 'init', 'vim', 'config']
                        : [];
                    if (this.prompt.trim().startsWith('/') && !this.activeSkill) {
                        const potentialSkillName = this.prompt.trim().slice(1).split(/\s+/)[0].toLowerCase();
                        if (!builtInCommands.includes(potentialSkillName)) {
                            const matchedSkill = this.findSkillByName(potentialSkillName);
                            if (!matchedSkill) {
                                this.showError(`Unknown skill: /${potentialSkillName}. Type / to see available skills.`);
                                return;
                            }
                            // If it matches, activate it and continue
                            this.activeSkill = matchedSkill;
                            // Remove the /command from prompt, keep any text after it
                            this.prompt = this.prompt.trim().slice(1 + potentialSkillName.length).trim();
                        }
                    }

                    // Block if uploads still in progress
                    if (attachments.isUploading) {
                        this.showError('Please wait for file uploads to complete');
                        return;
                    }

                    // Build the prompt - prepend skill instructions if active
                    let userPrompt = this.prompt;
                    if (this.activeSkill) {
                        const skillHeader = `**PocketDev Skill: ${this.activeSkill.name}**\n\n${this.activeSkill.instructions}`;
                        if (userPrompt.trim()) {
                            userPrompt = skillHeader + '\n\n---\n\n' + userPrompt;
                        } else {
                            userPrompt = skillHeader;
                        }
                        this.activeSkill = null; // Clear after use
                    }
                    const filePaths = attachments.getFilePaths();

                    if (filePaths.length > 0) {
                        const fileSection = '\n\n---\n**Attached Files:**\n' +
                            filePaths.map(p => `- ${p}`).join('\n') +
                            '\n---\n\nPlease read and analyze the attached files as needed.';

                        if (userPrompt.trim()) {
                            userPrompt = userPrompt + fileSection;
                        } else {
                            userPrompt = 'Please analyze the following attached files:' + fileSection;
                        }
                    }

                    if (this.isStreaming) {
                        if (!this.canQueueFollowUp || !this.currentConversationUuid) return;
                        this.prompt = '';
                        this.persistSessionUi();
                        attachments.clear(false);
                        await this.queueFollowUpMessage(userPrompt);
                        return;
                    }

                    const leftoverUuid = this.currentConversationUuid;
                    const leftoverItems = [...(this.followUpsByConversation[leftoverUuid] || [])];
                    const typedPrompt = userPrompt;
                    if (leftoverItems.length > 0) {
                        const parts = leftoverItems
                            .map((item) => {
                                const ts = (item.queued_at || '').trim();
                                const p = (item.prompt || '').trim();
                                return p ? (ts ? `${ts}: ${p}` : p) : '';
                            })
                            .filter(Boolean);
                        if (parts.length) {
                            const leftover = 'This prompt was added mid stream: ' + parts.join('. ');
                            userPrompt = typedPrompt.trim() ? leftover + '\n\n' + typedPrompt : leftover;
                        }
                    }

                    this.prompt = '';
                    this.persistSessionUi();

                    // Validate agent exists in current workspace
                    const agentValid = this.currentAgentId && this.agents.some(a => a.id === this.currentAgentId);
                    if (!agentValid) {
                        if (this.agents.length > 0) {
                            // Agents available but none/invalid selected - show selector
                            this.showAgentSelector = true;
                        } else {
                            // No agents in this workspace
                            this.showError('No agents available in this workspace. Please switch workspaces or create an agent.');
                        }
                        this.prompt = userPrompt; // Restore prompt
                        return;
                    }

                    // Create conversation if needed — never when this session already has a chat
                    if (!this.currentConversationUuid) {

                        try {
                            const createBody = {
                                working_directory: this.currentWorkspace?.working_directory_path || '/workspace',
                                workspace_id: this.currentWorkspaceId,
                                agent_id: this.currentAgentId,
                                title: userPrompt.substring(0, 50),
                            };
                            // Note: When using agent_id, the server uses agent settings for reasoning.
                            // The explicit provider-specific settings below are only for legacy/fallback mode.

                            const response = await fetch('/api/conversations', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify(createBody)
                            });
                            const data = await response.json();
                            this.currentConversationUuid = data.conversation.uuid;
                            this.currentConversationTitle = data.conversation.title || null;

                            // Load the full session (same path as a page refresh) so
                            // screen tabs appear immediately for new Grok/Cursor chats.
                            const newSessionId = data.conversation?.screen?.session?.id
                                || data.conversation?.screen?.session_id;
                            if (newSessionId) {
                                console.log('[DEBUG] New conversation has session:', newSessionId);
                                await this.loadSession(newSessionId);
                                if (data.conversation.screen.id) {
                                    this.activeScreenId = data.conversation.screen.id;
                                }
                                await this.fetchSessions();
                            }
                            // Lock provider after loadSession — that path resets it for empty chats
                            this.conversationProvider = this.provider;
                        } catch (err) {
                            this.showError('Failed to create conversation: ' + err.message);
                            this.prompt = userPrompt; // Restore prompt so user can retry
                            return;
                        }
                    }

                    // Add user message to UI
                    this.messages.push({
                        id: 'msg-' + Date.now(),
                        role: 'user',
                        content: userPrompt,
                        timestamp: new Date().toISOString(),
                        collapsed: false
                    });
                    this.rememberPendingUserMessage(this.currentConversationUuid, userPrompt);
                    this.autoScrollEnabled = true; // Re-enable auto-scroll on new message
                    this.scrollToBottom();

                    // Reset stream state for the new message stream
                    this.lastEventIndex = 0;
                    this._justCompletedStream = false;
                    // Stream phase is set in connectToStreamEvents() after disconnectFromStream()
                    this._streamStore.resetStreamState();

                    try {
                        // Build stream request body
                        // NOTE: Reasoning/thinking settings are loaded from the agent on the backend
                        const streamBody = {
                            prompt: typedPrompt,
                            response_level: this.responseLevel,
                            model: this.model
                        };

                        // Start the background streaming job
                        const response = await fetch(`/api/conversations/${this.currentConversationUuid}/stream`, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify(streamBody)
                        });

                        const data = await response.json();

                        if (!data.success) {
                            this.showError(data.error || 'Failed to start streaming');
                            this.prompt = typedPrompt; // Restore prompt so user can retry
                            this.setFollowUpsFor(leftoverUuid, leftoverItems);
                            return;
                        }

                        this.setFollowUpsFor(leftoverUuid, []);

                        // Capture the stream start timestamp for accurate message times
                        if (data.started_at) {
                            this._streamState.startedAt = data.started_at;
                        }

                        // Clear attachments UI now that stream job has started
                        // (keep files on disk for Claude to read)
                        attachments.clear(false);

                        // Connect to stream events SSE endpoint
                        await this.connectToStreamEvents();

                    } catch (err) {
                        this.showError('Failed to start streaming: ' + err.message);
                        this.isStreaming = false;
                        this.prompt = userPrompt; // Restore prompt so user can retry
                    }
                },

                // Connect to stream events - delegates to _streamStore
                async connectToStreamEvents(fromIndex = 0, startupRetryCount = 0, networkRetryCount = 0) {
                    return this._streamStore?.connectToStreamEvents(fromIndex, startupRetryCount, networkRetryCount);
                },

                // Disconnect from stream - delegates to _streamStore
                disconnectFromStream() {
                    return this._streamStore?.disconnectFromStream();
                },

                // Abort the current stream - delegates to _streamStore
                async abortStream() {
                    return this._streamStore?.abortStream();
                },

                async queueFollowUpMessage(prompt) {
                    const uuid = this.currentConversationUuid;
                    if (!uuid) return;
                    try {
                        const response = await fetch(`/api/conversations/${uuid}/follow-ups`, {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                            },
                            body: JSON.stringify({ prompt }),
                        });
                        const data = await response.json();
                        if (!data.success) {
                            this.showError(data.error || 'Failed to queue follow-up');
                            this.prompt = prompt;
                            return;
                        }
                        this.setFollowUpsFor(uuid, data.queue || []);
                    } catch (err) {
                        this.showError('Failed to queue follow-up: ' + err.message);
                        this.prompt = prompt;
                    }
                },

                async cancelFollowUp(id) {
                    const uuid = this.currentConversationUuid;
                    if (!uuid) return;
                    try {
                        const response = await fetch(`/api/conversations/${uuid}/follow-ups/${id}`, {
                            method: 'DELETE',
                            headers: {
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                            },
                        });
                        const data = await response.json();
                        const fallback = (this.followUpsByConversation[uuid] || []).filter(item => item.id !== id);
                        this.setFollowUpsFor(uuid, data.queue || fallback);
                    } catch (err) {
                        this.showError('Failed to cancel follow-up: ' + err.message);
                    }
                },

                // Handle a single stream event - delegates to _streamStore
                handleStreamEvent(event) {
                    // Follow-up user turns must update Alpine `messages` directly.
                    // The Vite bundle can lag behind Blade, and messageStore.push
                    // does not always trigger the chat list to re-render.
                    if (event.type === 'user_message') {
                        const streamUuid = this._streamStore?._connectedUuid;
                        this.setFollowUpsFor(streamUuid, []);
                        if (streamUuid && streamUuid !== this.currentConversationUuid) {
                            return;
                        }
                        const content = event.content || '';
                        const last = this.messages[this.messages.length - 1];
                        if (!(last?.role === 'user' && last.content === content)) {
                            this.messages.push({
                                id: 'msg-' + Date.now() + '-followup',
                                role: 'user',
                                content,
                                timestamp: new Date().toISOString(),
                                collapsed: false,
                            });
                        }
                        this._streamStore?.resetStreamState();
                        this.scrollToBottom();
                        return;
                    }
                    return this._streamStore?.handleStreamEvent(event);
                },

                // Connection indicator state - delegates to _streamStore
                getIndicatorState() {
                    return this._streamStore?.getIndicatorState() ?? 'hidden';
                },

                // Get current provider's reasoning config from loaded providers data
                get currentReasoningConfig() {
                    return this.providers[this.provider]?.reasoning_config || {};
                },

                // Get Anthropic thinking levels from config
                get anthropicThinkingLevels() {
                    return this.currentReasoningConfig.levels || [
                        { name: 'Off', budget_tokens: 0 },
                        { name: 'Light', budget_tokens: 4000 },
                        { name: 'Standard', budget_tokens: 10000 },
                        { name: 'Deep', budget_tokens: 20000 },
                        { name: 'Maximum', budget_tokens: 32000 },
                    ];
                },

                // Get OpenAI effort levels from config
                get openaiEffortLevels() {
                    return this.currentReasoningConfig.effort_levels || [
                        { value: 'none', name: 'Off' },
                        { value: 'low', name: 'Light' },
                        { value: 'medium', name: 'Standard' },
                        { value: 'high', name: 'Deep' },
                    ];
                },

                // Get OpenAI Compatible effort levels from config
                get openaiCompatibleEffortLevels() {
                    // Get from provider-specific config, fallback to standard effort levels
                    const providerConfig = this.providers?.openai_compatible?.reasoning_config;
                    return providerConfig?.effort_levels || [
                        { value: 'none', name: 'Off', description: 'No reasoning' },
                        { value: 'low', name: 'Light', description: 'Basic reasoning' },
                        { value: 'medium', name: 'Standard', description: 'Balanced reasoning' },
                        { value: 'high', name: 'Deep', description: 'Maximum reasoning' },
                    ];
                },

                // Get Claude Code thinking levels from config
                get claudeCodeThinkingLevels() {
                    return this.currentReasoningConfig.levels || [
                        { name: 'Off', thinking_tokens: 0 },
                        { name: 'Light', thinking_tokens: 4000 },
                        { name: 'Standard', thinking_tokens: 10000 },
                        { name: 'Deep', thinking_tokens: 20000 },
                        { name: 'Maximum', thinking_tokens: 32000 },
                    ];
                },

                // Get available tools for Claude Code from config
                // Filters to only enabled tools (tools now come as objects with enabled status)
                get claudeCodeAvailableTools() {
                    const tools = this.providers.claude_code?.available_tools || [];
                    // Filter to only enabled tools, return just names for the multi-select
                    return tools
                        .filter(t => typeof t === 'string' || t.enabled !== false)
                        .map(t => typeof t === 'string' ? t : t.name);
                },

                // Get display name for current reasoning setting
                get currentReasoningName() {
                    if (this.provider === 'anthropic') {
                        const level = this.anthropicThinkingLevels.find(l => l.budget_tokens === this.anthropicThinkingBudget);
                        return level?.name || 'Off';
                    } else if (this.provider === 'openai') {
                        const level = this.openaiEffortLevels.find(l => l.value === this.openaiReasoningEffort);
                        return level?.name || 'Off';
                    } else if (this.provider === 'openai_compatible') {
                        const level = this.openaiCompatibleEffortLevels.find(l => l.value === this.openaiCompatibleReasoningEffort);
                        return level?.name || 'Off';
                    } else if (this.provider === 'claude_code') {
                        const level = this.claudeCodeThinkingLevels.find(l => l.thinking_tokens === this.claudeCodeThinkingTokens);
                        return level?.name || 'Off';
                    }
                    return 'Off';
                },

                // Cycle through reasoning levels (for button tap)
                cycleReasoningLevel() {
                    if (this.provider === 'anthropic') {
                        const levels = this.anthropicThinkingLevels;
                        const currentIndex = levels.findIndex(l => l.budget_tokens === this.anthropicThinkingBudget);
                        const nextIndex = (currentIndex + 1) % levels.length;
                        this.anthropicThinkingBudget = levels[nextIndex].budget_tokens;
                    } else if (this.provider === 'openai') {
                        const levels = this.openaiEffortLevels;
                        const currentIndex = levels.findIndex(l => l.value === this.openaiReasoningEffort);
                        const nextIndex = (currentIndex + 1) % levels.length;
                        this.openaiReasoningEffort = levels[nextIndex].value;
                    } else if (this.provider === 'openai_compatible') {
                        const levels = this.openaiCompatibleEffortLevels;
                        const currentIndex = levels.findIndex(l => l.value === this.openaiCompatibleReasoningEffort);
                        const nextIndex = (currentIndex + 1) % levels.length;
                        this.openaiCompatibleReasoningEffort = levels[nextIndex].value;
                    } else if (this.provider === 'claude_code') {
                        const levels = this.claudeCodeThinkingLevels;
                        const currentIndex = levels.findIndex(l => l.thinking_tokens === this.claudeCodeThinkingTokens);
                        const nextIndex = (currentIndex + 1) % levels.length;
                        this.claudeCodeThinkingTokens = levels[nextIndex].thinking_tokens;
                    }
                    this.saveDefaultSettings();
                },

                showError(message) {
                    this.errorMessage = message;
                    this.showErrorModal = true;
                },

                scrollToBottom() {
                    if (!this.autoScrollEnabled) return;
                    this.$nextTick(() => {
                        // Use requestAnimationFrame to wait for browser layout/paint completion
                        // This fixes desktop where flexbox layout calculation may not be done after $nextTick
                        requestAnimationFrame(() => {
                            const container = document.getElementById('messages');
                            if (container) {
                                container.scrollTop = container.scrollHeight + 1; // +1 to handle sub-pixel rounding
                                this.isAtBottom = true;
                            }
                        });
                    });
                },

                scrollToTurn(turnNumber) {
                    this.$nextTick(() => {
                        // Small delay to ensure DOM is fully rendered
                        setTimeout(() => {
                            const selector = `[data-turn="${turnNumber}"]`;
                            const turnElement = document.querySelector(selector);

                            if (turnElement) {
                                const container = document.getElementById('messages');
                                if (container) {
                                    // Calculate scroll position to put element at top (with small offset)
                                    const containerRect = container.getBoundingClientRect();
                                    const elementRect = turnElement.getBoundingClientRect();
                                    const currentScrollTop = container.scrollTop;
                                    const topOffset = 16; // Small padding from top
                                    const newScrollTop = currentScrollTop + (elementRect.top - containerRect.top) - topOffset;
                                    container.scrollTop = Math.max(0, newScrollTop);
                                }
                                // Brief highlight effect
                                turnElement.classList.add('bg-blue-900/30');
                                setTimeout(() => turnElement.classList.remove('bg-blue-900/30'), 2000);
                                this.isAtBottom = false;
                            } else {
                                // Fallback to bottom if turn not found
                                this.debugLog('scrollToTurn: turn not found', { turnNumber });
                                this.autoScrollEnabled = true;
                                this.scrollToBottom();
                            }
                        }, 100);
                    });
                },

                handleMessagesScroll(event) {
                    // Ignore scroll events during conversation loading
                    if (this.ignoreScrollEvents) return;

                    const container = event.target;
                    // Check if user is at bottom (within 50px threshold)
                    const diff = container.scrollHeight - container.scrollTop - container.clientHeight;
                    const atBottom = diff < 50;

                    this.isAtBottom = atBottom;

                    // Only disable auto-scroll during streaming when user scrolls up
                    if (this.isStreaming && !atBottom) {
                        this.autoScrollEnabled = false;
                    }
                },

                debugLog(message, data = null) {
                    // Use global debug logger (defined in app.js)
                    if (typeof debugLog === 'function') {
                        debugLog(message, data);
                    } else {
                        console.log(`[DEBUG] ${message}`, data ?? '');
                    }
                },

                copyDebugWithState() {
                    // Get current state
                    const state = {
                        loadingConversation: this.loadingConversation,
                        isAtBottom: this.isAtBottom,
                        autoScrollEnabled: this.autoScrollEnabled,
                        ignoreScrollEvents: this.ignoreScrollEvents,
                        isStreaming: this.isStreaming,
                        messagesCount: this.messages.length
                    };

                    // Get scroll container info
                    const container = document.getElementById('messages');
                    const scrollInfo = container ? {
                        scrollTop: Math.round(container.scrollTop),
                        scrollHeight: container.scrollHeight,
                        clientHeight: container.clientHeight,
                        diff: Math.round(container.scrollHeight - container.scrollTop - container.clientHeight)
                    } : null;

                    // Build output
                    let text = `=== Current State ===\n`;
                    text += `loadingConversation: ${state.loadingConversation}\n`;
                    text += `isAtBottom: ${state.isAtBottom}\n`;
                    text += `autoScrollEnabled: ${state.autoScrollEnabled}\n`;
                    text += `ignoreScrollEvents: ${state.ignoreScrollEvents}\n`;
                    text += `isStreaming: ${state.isStreaming}\n`;
                    text += `messagesCount: ${state.messagesCount}\n`;
                    if (scrollInfo) {
                        text += `\n=== Scroll Info ===\n`;
                        text += `scrollTop: ${scrollInfo.scrollTop}\n`;
                        text += `scrollHeight: ${scrollInfo.scrollHeight}\n`;
                        text += `clientHeight: ${scrollInfo.clientHeight}\n`;
                        text += `diff (from bottom): ${scrollInfo.diff}\n`;
                    }
                    text += `\n=== Debug Logs ===\n`;

                    // Add logs from store
                    const logs = Alpine.store('debug').logs;
                    text += logs.map(log => {
                        const dataStr = log.data !== null ? ' ' + (typeof log.data === 'object' ? JSON.stringify(log.data) : log.data) : '';
                        return `[${log.timestamp}] ${log.message}${dataStr}`;
                    }).join('\n');

                    navigator.clipboard.writeText(text);
                },

                async copyStreamLogPath() {
                    if (!this.currentConversationUuid) {
                        this.debugLog('No conversation selected');
                        return;
                    }

                    try {
                        const response = await fetch(`/api/conversations/${this.currentConversationUuid}/stream-log-path`);

                        if (!response.ok) {
                            const errorText = await response.text();
                            console.error('Failed to get stream log path:', response.status, response.statusText, errorText);
                            this.debugLog('Failed to get log path', {
                                status: response.status,
                                statusText: response.statusText,
                                body: errorText.substring(0, 200)
                            });
                            return;
                        }

                        const contentType = response.headers.get('content-type');
                        if (!contentType || !contentType.includes('application/json')) {
                            const text = await response.text();
                            console.error('Unexpected response type:', contentType, text);
                            this.debugLog('Unexpected response type', { contentType, body: text.substring(0, 200) });
                            return;
                        }

                        const data = await response.json();

                        if (data.path) {
                            await navigator.clipboard.writeText(data.path);
                            this.debugLog('Stream log path copied', {
                                path: data.path,
                                exists: data.exists,
                                size: data.size
                            });
                        }
                    } catch (err) {
                        console.error('Failed to get stream log path:', err);
                        this.debugLog('Failed to copy log path', { error: err.message });
                    }
                },

                renderMarkdown(text) {
                    if (!text) return '';

                    // Hide unclosed mermaid code blocks during streaming
                    // Only render mermaid when the closing ``` is present
                    let processedText = text;
                    const lowerText = text.toLowerCase();
                    const lastMermaidStart = lowerText.lastIndexOf('```mermaid');

                    if (lastMermaidStart !== -1) {
                        // Find where the ```mermaid line ends (after any trailing chars like \n)
                        const openingLineEnd = text.indexOf('\n', lastMermaidStart);
                        if (openingLineEnd === -1) {
                            // No newline after ```mermaid yet - definitely incomplete
                            processedText = text.substring(0, lastMermaidStart);
                        } else {
                            // Check if there's a closing ``` on its own line after the opening
                            const contentAfterOpening = text.substring(openingLineEnd);
                            // Match ``` that's at the start of a line (after \n) and followed by newline or end
                            if (!/\n```\s*(?:\n|$)/.test(contentAfterOpening)) {
                                // Unclosed mermaid block - hide it completely until closed
                                processedText = text.substring(0, lastMermaidStart);
                            }
                        }
                    }

                    // Parse markdown, linkify file paths, then sanitize
                    let html = marked.parse(processedText);
                    html = window.linkifyFilePaths(html);

                    // Wrap tables in scrollable container for mobile
                    html = html.replace(/<table>/g, '<div class="table-wrapper"><table>');
                    html = html.replace(/<\/table>/g, '</table></div>');

                    html = window.stripAlpineDirectives(html);

                    return html;
                },

                // Mermaid diagram rendering - delegates to global function
                // Used by chat messages; file preview calls window.renderMermaidDiagrams directly
                async renderMermaidDiagrams(containerEl) {
                    return window.renderMermaidDiagrams(containerEl);
                },

                formatTimestamp(ts) {
                    if (!ts) return '';
                    const d = new Date(ts);
                    return d.toLocaleDateString('en-GB').replace(/\//g, '-') + ' ' +
                           d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false });
                },

                formatDate(ts) {
                    if (!ts) return '';
                    const d = new Date(ts);
                    return d.toLocaleDateString('en-GB').replace(/\//g, '-') + ' ' +
                           d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false });
                },

                formatDuration(startedAt, finishedAt) {
                    if (!startedAt || !finishedAt) return '';
                    const ms = new Date(finishedAt) - new Date(startedAt);
                    if (isNaN(ms) || ms < 0) return '';
                    if (ms < 1000) return '<1s';
                    const totalSeconds = Math.floor(ms / 1000);
                    if (totalSeconds < 60) return totalSeconds + 's';
                    const minutes = Math.floor(totalSeconds / 60);
                    const seconds = totalSeconds % 60;
                    if (minutes < 60) return minutes + 'm ' + seconds + 's';
                    const hours = Math.floor(minutes / 60);
                    const remainingMinutes = minutes % 60;
                    return hours + 'h ' + remainingMinutes + 'm';
                },

                // Context window tracking helpers
                getContextBarColorClass() {
                    switch (this.contextWarningLevel) {
                        case 'danger': return 'bg-red-500';
                        case 'warning': return 'bg-yellow-500';
                        default: return 'bg-blue-500';
                    }
                },

                formatTokenCountShort(n) {
                    const num = Number(n) || 0;
                    if (num >= 1_000_000) return (num / 1_000_000).toFixed(1) + 'M';
                    if (num >= 10_000) return (num / 1000).toFixed(1) + 'k';
                    if (num >= 1000) return (num / 1000).toFixed(1) + 'k';
                    return String(num);
                },

                formatContextUsage() {
                    if (!this.contextWindowSize) return 'Context: --';
                    const used = this.formatTokenCountShort(this.lastContextTokens);
                    const total = this.formatTokenCountShort(this.contextWindowSize);
                    return `${used} / ${total} tokens`;
                },

                updateContextWarningLevel() {
                    if (this.contextPercentage >= 90) {
                        this.contextWarningLevel = 'danger';
                    } else if (this.contextPercentage >= 75) {
                        this.contextWarningLevel = 'warning';
                    } else {
                        this.contextWarningLevel = 'safe';
                    }
                },

                resetContextTracking() {
                    this.contextWindowSize = 0;
                    this.lastContextTokens = 0;
                    this.contextPercentage = 0;
                    this.contextWarningLevel = 'safe';
                },

                copyMessageContent(msg) {
                    let content = msg.content || '';
                    if (msg.role === 'tool' && msg.toolInput) {
                        // For tools, include tool name and input
                        const input = typeof msg.toolInput === 'string' ? msg.toolInput : JSON.stringify(msg.toolInput, null, 2);
                        content = `Tool: ${msg.toolName || 'Unknown'}\n\nInput:\n${input}`;
                        if (msg.toolResult) {
                            content += `\n\nResult:\n${msg.toolResult}`;
                        }
                    }
                    navigator.clipboard.writeText(content)
                        .then(() => {
                            this.copiedMessageId = msg.id;
                            setTimeout(() => {
                                if (this.copiedMessageId === msg.id) {
                                    this.copiedMessageId = null;
                                }
                            }, 1500);
                        })
                        .catch(err => {
                            console.error('Failed to copy:', err);
                        });
                },

                formatToolContent(msg) {
                    if (!msg.toolInput) return '';
                    const showFull = msg.showFullContent || false;
                    const inputLimit = showFull ? Infinity : 100;
                    const resultLimit = showFull ? Infinity : 500;

                    try {
                        const input = typeof msg.toolInput === 'string' ? JSON.parse(msg.toolInput) : msg.toolInput;
                        let html = '';

                        if (msg.toolName === 'Bash' || msg.toolName === 'bash') {
                            html += `<div><span class="text-blue-300 font-semibold">Command:</span> <code class="text-blue-100">${this.escapeHtml(input.command || '')}</code></div>`;
                            if (input.description) {
                                html += `<div><span class="text-blue-300 font-semibold">Description:</span> ${this.escapeHtml(input.description)}</div>`;
                            }
                        } else if (msg.toolName === 'Read' || msg.toolName === 'read') {
                            const filePath = input.file_path || input.path || '';
                            html += `<div><span class="text-blue-300 font-semibold">File:</span> ${this.escapeHtml(filePath)}</div>`;
                        } else if (msg.toolName === 'Edit' || msg.toolName === 'edit' || msg.toolName === 'Write' || msg.toolName === 'write') {
                            const filePath = input.file_path || input.path || '';
                            html += `<div><span class="text-blue-300 font-semibold">File:</span> ${this.escapeHtml(filePath)}</div>`;
                            const oldStr = input.old_string || input.oldText || '';
                            const newStr = input.new_string || input.newText || input.streamContent || '';
                            if (oldStr) {
                                const preview = oldStr.length > inputLimit ? oldStr.substring(0, inputLimit) + '...' : oldStr;
                                html += `<div><span class="text-blue-300 font-semibold">Find:</span> <pre class="mt-1 text-red-200 bg-red-950/30 px-2 py-1 rounded whitespace-pre-wrap text-xs">${this.escapeHtml(preview)}</pre></div>`;
                            }
                            if (newStr) {
                                const preview = newStr.length > inputLimit ? newStr.substring(0, inputLimit) + '...' : newStr;
                                html += `<div><span class="text-blue-300 font-semibold">Replace:</span> <pre class="mt-1 text-green-200 bg-green-950/30 px-2 py-1 rounded whitespace-pre-wrap text-xs">${this.escapeHtml(preview)}</pre></div>`;
                            }
                        } else {
                            // Generic: show all params
                            for (const [key, value] of Object.entries(input)) {
                                let displayValue;
                                if (typeof value === 'string') {
                                    displayValue = value.length > inputLimit ? value.substring(0, inputLimit) + '...' : value;
                                } else {
                                    const jsonStr = JSON.stringify(value);
                                    displayValue = jsonStr.length > inputLimit ? jsonStr.substring(0, inputLimit) + '...' : jsonStr;
                                }
                                html += `<div><span class="text-blue-300 font-semibold">${this.escapeHtml(key)}:</span> ${this.escapeHtml(displayValue)}</div>`;
                            }
                        }

                        // Add result section if available
                        if (msg.toolResult) {
                            const resultText = typeof msg.toolResult === 'string' ? msg.toolResult : JSON.stringify(msg.toolResult, null, 2);
                            const resultPreview = resultText.length > resultLimit ? resultText.substring(0, resultLimit) + '...' : resultText;
                            html += `<div class="mt-3 pt-3 border-t border-blue-500/20">
                                <div class="text-blue-300 font-semibold mb-1">Result:</div>
                                <pre class="text-green-200 bg-blue-950/50 px-2 py-1 rounded whitespace-pre-wrap text-xs">${this.escapeHtml(resultPreview)}</pre>
                            </div>`;
                        }

                        return html;
                    } catch (e) {
                        const rawToolContent = msg.toolPartialInput || msg.toolInput || msg.content || '';
                        return `<pre class="whitespace-pre-wrap break-all text-xs">${this.escapeHtml(rawToolContent)}</pre>`;
                    }
                },

                isToolContentTruncated(msg) {
                    if (!msg.toolInput) return false;
                    try {
                        const input = typeof msg.toolInput === 'string' ? JSON.parse(msg.toolInput) : msg.toolInput;

                        // Check input fields
                        if (msg.toolName === 'Edit' || msg.toolName === 'edit') {
                            if (input.old_string && input.old_string.length > 100) return true;
                            if (input.new_string && input.new_string.length > 100) return true;
                        } else if (msg.toolName !== 'Bash' && msg.toolName !== 'bash' && msg.toolName !== 'Read' && msg.toolName !== 'read') {
                            for (const value of Object.values(input)) {
                                if (typeof value === 'string' && value.length > 100) return true;
                                if (typeof value !== 'string' && JSON.stringify(value).length > 100) return true;
                            }
                        }

                        // Check result
                        if (msg.toolResult) {
                            const resultText = typeof msg.toolResult === 'string' ? msg.toolResult : JSON.stringify(msg.toolResult, null, 2);
                            if (resultText.length > 500) return true;
                        }

                        return false;
                    } catch (e) {
                        return false;
                    }
                },

                escapeHtml(text) {
                    if (!text) return '';
                    return String(text).replace(/</g, '&lt;').replace(/>/g, '&gt;');
                },

                showMessageBreakdown(msg) {
                    this.breakdownMessage = msg;
                    this.showMessageDetails = true;
                },

                // ==================== Pricing Helpers ====================

                getPricing(modelId) {
                    // Look up pricing for a specific model, fallback to default
                    return this.modelPricing[modelId] || this.defaultPricing;
                },

                calculateCost(modelId, inputTokens, outputTokens, cacheCreation = 0, cacheRead = 0) {
                    const pricing = this.getPricing(modelId);
                    return (
                        (inputTokens * pricing.input) +
                        (outputTokens * pricing.output) +
                        (cacheCreation * pricing.cacheWrite) +
                        (cacheRead * pricing.cacheRead)
                    ) / 1000000;
                },

                openPricingForModel(modelId) {
                    this.pricingModel = modelId;
                    // Determine provider from model ID
                    if (modelId.startsWith('claude-') || modelId.startsWith('anthropic')) {
                        this.pricingProvider = 'anthropic';
                    } else if (modelId.startsWith('gpt-') || modelId.startsWith('o1')) {
                        this.pricingProvider = 'openai';
                    }
                    this.showPricingSettings = true;
                },

                get currentPricing() {
                    return this.getPricing(this.pricingModel);
                },

                get pricingModelsForProvider() {
                    // Return models that match the current pricing provider
                    return Object.entries(this.modelPricing)
                        .filter(([id, _]) => {
                            if (this.pricingProvider === 'anthropic') {
                                return id.startsWith('claude-');
                            } else if (this.pricingProvider === 'openai') {
                                return id.startsWith('gpt-') || id.startsWith('o1');
                            }
                            return true;
                        })
                        .reduce((acc, [id, data]) => {
                            acc[id] = data;
                            return acc;
                        }, {});
                },

                // ==================== Voice Recording ====================

                async checkOpenAiKey() {
                    try {
                        const response = await fetch('/api/claude/openai-key/check');
                        const data = await response.json();
                        this.openAiKeyConfigured = data.configured;
                    } catch (err) {
                        console.error('OpenAI key check failed:', err);
                    }
                },

                async checkAnthropicKey() {
                    try {
                        const response = await fetch('/api/claude/anthropic-key/check');
                        const data = await response.json();
                        this.anthropicKeyConfigured = data.configured;
                    } catch (err) {
                        console.error('Anthropic key check failed:', err);
                    }
                },

                async saveAnthropicKey() {
                    if (!this.anthropicKeyInput || this.anthropicKeyInput.length < 20) {
                        this.showError('Please enter a valid Anthropic API key');
                        return;
                    }

                    try {
                        const response = await fetch('/api/claude/anthropic-key', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                            },
                            body: JSON.stringify({ api_key: this.anthropicKeyInput })
                        });

                        if (response.ok) {
                            this.anthropicKeyConfigured = true;
                            this.showClaudeCodeAuthModal = false;
                            this.anthropicKeyInput = '';
                            // Refresh providers to update availability
                            await this.fetchProviders();
                        } else {
                            this.showError('Failed to save API key');
                        }
                    } catch (err) {
                        console.error('Error saving Anthropic key:', err);
                        this.showError('Error saving API key');
                    }
                },

                async toggleVoiceRecording() {
                    if (this.isRecording) {
                        this.stopVoiceRecording();
                    } else {
                        if (!this.openAiKeyConfigured) {
                            this.showOpenAiModal = true;
                            return;
                        }
                        await this.startVoiceRecording();
                    }
                },

                async startVoiceRecording() {
                    if (this.useFileUploadTranscription) {
                        await this.startFileUploadRecording();
                    } else {
                        await this.startRealtimeRecording();
                    }
                },

                // ==================== File Upload Recording ====================
                // Records full audio, then uploads for transcription (better for pauses)

                async startFileUploadRecording() {
                    try {
                        const stream = await navigator.mediaDevices.getUserMedia({
                            audio: {
                                echoCancellation: false,
                                noiseSuppression: false,
                                autoGainControl: false
                            }
                        });

                        // Find supported MIME type
                        const mimeTypes = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/ogg'];
                        const selectedMimeType = mimeTypes.find(t => MediaRecorder.isTypeSupported(t)) || '';

                        this.mediaRecorder = new MediaRecorder(stream,
                            selectedMimeType ? { mimeType: selectedMimeType } : {}
                        );
                        this.audioChunks = [];

                        this.mediaRecorder.ondataavailable = (e) => {
                            if (e.data.size > 0) this.audioChunks.push(e.data);
                        };

                        this.mediaRecorder.onstop = () => this.processFileUploadRecording();

                        this.mediaRecorder.start(1000); // 1-second chunks
                        this.isRecording = true;
                    } catch (err) {
                        console.error('Error starting recording:', err);
                        this.showError('Could not access microphone. Please check permissions.');
                    }
                },

                stopFileUploadRecording() {
                    if (this.mediaRecorder && this.mediaRecorder.state !== 'inactive') {
                        this.mediaRecorder.requestData(); // Flush any pending audio before stopping
                        this.mediaRecorder.stop();
                        this.isRecording = false;
                        this.isProcessing = true; // Show processing state while uploading
                        this.mediaRecorder.stream.getTracks().forEach(track => track.stop());
                    }
                },

                async processFileUploadRecording() {
                    try {
                        const mimeType = this.mediaRecorder?.mimeType || 'audio/webm';
                        const audioBlob = new Blob(this.audioChunks, { type: mimeType });

                        if (audioBlob.size < 1000) {
                            this.showError('Recording too short. Please speak for at least 1 second.');
                            this.isProcessing = false;
                            return;
                        }

                        if (audioBlob.size > 25 * 1024 * 1024) {
                            this.showError('Recording too large (max 25MB). Please record a shorter message.');
                            this.isProcessing = false;
                            return;
                        }

                        // Determine file extension from MIME type
                        let ext = 'webm';
                        if (mimeType.includes('mp4')) ext = 'm4a';
                        else if (mimeType.includes('ogg')) ext = 'ogg';

                        const formData = new FormData();
                        formData.append('audio', audioBlob, `recording.${ext}`);

                        const response = await fetch('/api/claude/transcribe', {
                            method: 'POST',
                            headers: {
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                            },
                            body: formData
                        });

                        if (response.status === 428) {
                            this.openAiKeyConfigured = false;
                            this.showOpenAiModal = true;
                            this.isProcessing = false;
                            return;
                        }

                        const data = await response.json();

                        if (data.success && data.transcription) {
                            // Append to existing prompt (preserve what user typed)
                            const existing = this.prompt.trim();
                            this.prompt = existing ? existing + '\n\n' + data.transcription : data.transcription;

                            if (this.autoSendAfterTranscription) {
                                this.autoSendAfterTranscription = false;
                                setTimeout(() => this.sendMessage(), 100);
                            } else {
                                // Focus the chat input after transcription
                                this.$nextTick(() => {
                                    this.focusPromptInput();
                                });
                            }
                        } else {
                            this.showError('Transcription failed: ' + (data.error || 'Unknown error'));
                        }
                    } catch (err) {
                        console.error('Error processing recording:', err);
                        this.showError('Error processing audio: ' + err.message);
                    } finally {
                        this.isProcessing = false;
                        this.audioChunks = [];
                        this.autoSendAfterTranscription = false;
                    }
                },

                // ==================== Realtime Streaming Recording ====================
                // Streams audio in real-time for live transcription (kept for future use)

                async startRealtimeRecording() {
                    try {
                        this.isProcessing = true;
                        // Preserve existing prompt text, add newlines if needed
                        this.realtimeTranscript = this.prompt.trim() ? this.prompt.trim() + '\n\n' : '';
                        this.currentTranscriptItemId = null;

                        // Get ephemeral token from backend
                        const sessionResponse = await fetch('/api/claude/transcribe/realtime-session', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                            }
                        });

                        if (sessionResponse.status === 428) {
                            this.openAiKeyConfigured = false;
                            this.showOpenAiModal = true;
                            this.isProcessing = false;
                            return;
                        }

                        const sessionData = await sessionResponse.json();
                        if (!sessionData.success || !sessionData.client_secret) {
                            throw new Error(sessionData.error || 'Failed to create transcription session');
                        }

                        // Connect to OpenAI Realtime API (GA - no beta header)
                        // TODO: Make WebSocket URL configurable to match backend's baseUrl setting
                        const wsUrl = 'wss://api.openai.com/v1/realtime?intent=transcription';
                        this.realtimeWs = new WebSocket(wsUrl, [
                            'realtime',
                            `openai-insecure-api-key.${sessionData.client_secret}`,
                        ]);

                        this.realtimeWs.onopen = async () => {
                            // Session config already applied via backend client_secrets call
                            await this.startAudioCapture();
                            this.isRecording = true;
                            this.isProcessing = false;
                        };

                        this.realtimeWs.onmessage = (event) => {
                            let msg;
                            try {
                                msg = JSON.parse(event.data);
                            } catch (e) {
                                console.error('[RT] Failed to parse message:', e);
                                return;
                            }

                            if (msg.type === 'conversation.item.input_audio_transcription.delta') {
                                if (msg.delta) {
                                    // Sync with any manual edits the user made during recording
                                    this.realtimeTranscript = this.prompt;

                                    // Add space between turns
                                    if (this.currentTranscriptItemId && this.currentTranscriptItemId !== msg.item_id) {
                                        this.realtimeTranscript += ' ';
                                    }
                                    this.currentTranscriptItemId = msg.item_id;
                                    this.realtimeTranscript += msg.delta;
                                    this.prompt = this.realtimeTranscript;
                                    this.scrollPromptToEnd();
                                }
                            } else if (msg.type === 'conversation.item.input_audio_transcription.completed') {
                                // Don't close on completed - there might be more turns pending.
                                // The timeout handles closing to ensure all deltas are received.
                                // See: https://platform.openai.com/docs/guides/realtime-transcription
                                // "ordering between completion events from different speech turns is not guaranteed"
                            } else if (msg.type === 'error') {
                                console.error('[RT] API error:', msg.error);
                                // Ignore empty buffer error when stopping
                                if (msg.error?.code === 'input_audio_buffer_commit_empty' && this.waitingForFinalTranscript) {
                                    this.finishStopRecording();
                                } else {
                                    this.showError('Transcription error: ' + (msg.error?.message || 'Unknown error'));
                                }
                            }
                        };

                        this.realtimeWs.onerror = (error) => {
                            console.error('WebSocket error:', error);
                            this.cleanupRealtimeSession();
                            this.showError('Connection error. Please try again.');
                        };

                        this.realtimeWs.onclose = () => {
                            this.cleanupRealtimeSession();
                        };

                    } catch (err) {
                        console.error('Error starting voice recording:', err);
                        this.isProcessing = false;
                        this.showError(err.message || 'Could not start voice recording.');
                    }
                },

                async startAudioCapture() {
                    try {
                        this.realtimeStream = await navigator.mediaDevices.getUserMedia({
                            audio: {
                                channelCount: 1,
                                echoCancellation: false,
                                noiseSuppression: false,
                                autoGainControl: false,
                            }
                        });

                        this.realtimeAudioContext = new (window.AudioContext || window.webkitAudioContext)();

                        if (this.realtimeAudioContext.state === 'suspended') {
                            await this.realtimeAudioContext.resume();
                        }

                        const nativeSampleRate = this.realtimeAudioContext.sampleRate;
                        const targetSampleRate = 24000;

                        const source = this.realtimeAudioContext.createMediaStreamSource(this.realtimeStream);

                        // Using ScriptProcessorNode (deprecated) instead of AudioWorkletNode because:
                        // - AudioWorklet's postMessage causes audio data loss due to async messaging latency
                        // - Proper AudioWorklet requires SharedArrayBuffer + ring buffer + COOP/COEP headers
                        // - ScriptProcessorNode works reliably and deprecation != removal (still in all browsers)
                        // Future: implement AudioWorklet with SharedArrayBuffer ring buffer pattern
                        // See: https://developer.chrome.com/blog/audio-worklet-design-pattern
                        const processor = this.realtimeAudioContext.createScriptProcessor(2048, 1, 1);

                        processor.onaudioprocess = (e) => {
                            if (!this.realtimeWs || this.realtimeWs.readyState !== WebSocket.OPEN) return;

                            const inputData = e.inputBuffer.getChannelData(0);

                            let resampledData;
                            if (nativeSampleRate !== targetSampleRate) {
                                const ratio = nativeSampleRate / targetSampleRate;
                                const newLength = Math.floor(inputData.length / ratio);
                                resampledData = new Float32Array(newLength);
                                for (let i = 0; i < newLength; i++) {
                                    const srcPos = i * ratio;
                                    const srcIndex = Math.floor(srcPos);
                                    const frac = srcPos - srcIndex;
                                    const nextIndex = Math.min(srcIndex + 1, inputData.length - 1);
                                    resampledData[i] = inputData[srcIndex] * (1 - frac) + inputData[nextIndex] * frac;
                                }
                            } else {
                                resampledData = inputData;
                            }

                            const pcm16 = new Int16Array(resampledData.length);
                            for (let i = 0; i < resampledData.length; i++) {
                                const s = Math.max(-1, Math.min(1, resampledData[i]));
                                pcm16[i] = s < 0 ? s * 0x8000 : s * 0x7FFF;
                            }

                            const base64Audio = this.arrayBufferToBase64(pcm16.buffer);
                            this.realtimeWs.send(JSON.stringify({
                                type: 'input_audio_buffer.append',
                                audio: base64Audio
                            }));
                        };

                        source.connect(processor);
                        // Connect through silent GainNode to prevent audio feedback
                        // (ScriptProcessorNode must be connected to work, but we don't want speaker output)
                        const silentGain = this.realtimeAudioContext.createGain();
                        silentGain.gain.value = 0;
                        processor.connect(silentGain);
                        silentGain.connect(this.realtimeAudioContext.destination);
                        this.realtimeAudioWorklet = processor;
                    } catch (err) {
                        console.error('Error capturing audio:', err);
                        throw new Error('Could not access microphone. Please check permissions.');
                    }
                },

                arrayBufferToBase64(buffer) {
                    const bytes = new Uint8Array(buffer);
                    let binary = '';
                    for (let i = 0; i < bytes.byteLength; i++) {
                        binary += String.fromCharCode(bytes[i]);
                    }
                    return btoa(binary);
                },

                stopVoiceRecording() {
                    if (this.useFileUploadTranscription) {
                        this.stopFileUploadRecording();
                    } else {
                        this.stopRealtimeRecording();
                    }
                },

                stopRealtimeRecording() {
                    if (!this.isRecording) return;

                    this.isRecording = false;

                    if (this.realtimeWs && this.realtimeWs.readyState === WebSocket.OPEN) {
                        // Always commit to flush any pending audio (empty buffer errors are ignored)
                        this.realtimeWs.send(JSON.stringify({ type: 'input_audio_buffer.commit' }));

                        // Always wait for transcription to complete (or timeout after 6s)
                        this.waitingForFinalTranscript = true;
                        this.stopTimeout = setTimeout(() => {
                            this.finishStopRecording();
                        }, 6000);
                    } else {
                        this.cleanupRealtimeSession();
                    }
                },

                finishStopRecording() {
                    if (this.stopTimeout) {
                        clearTimeout(this.stopTimeout);
                        this.stopTimeout = null;
                    }
                    this.waitingForFinalTranscript = false;

                    if (this.realtimeWs) {
                        this.realtimeWs.close();
                    }
                    this.cleanupRealtimeSession();

                    // Handle auto-send or focus input
                    if (this.autoSendAfterTranscription && this.prompt.trim()) {
                        this.autoSendAfterTranscription = false;
                        setTimeout(() => this.sendMessage(), 100);
                    } else {
                        // Focus the chat input after transcription
                        this.$nextTick(() => {
                            this.focusPromptInput();
                        });
                    }
                },

                cleanupRealtimeSession() {
                    // Stop audio processing
                    if (this.realtimeAudioWorklet) {
                        this.realtimeAudioWorklet.disconnect();
                        this.realtimeAudioWorklet = null;
                    }

                    // Close audio context
                    if (this.realtimeAudioContext) {
                        this.realtimeAudioContext.close();
                        this.realtimeAudioContext = null;
                    }

                    // Stop microphone stream
                    if (this.realtimeStream) {
                        this.realtimeStream.getTracks().forEach(track => track.stop());
                        this.realtimeStream = null;
                    }

                    // Close WebSocket
                    if (this.realtimeWs) {
                        if (this.realtimeWs.readyState === WebSocket.OPEN) {
                            this.realtimeWs.close();
                        }
                        this.realtimeWs = null;
                    }

                    this.isRecording = false;
                    this.isProcessing = false;
                },

                async saveOpenAiKey() {
                    if (!this.openAiKeyInput || this.openAiKeyInput.length < 20) {
                        this.showError('Please enter a valid OpenAI API key');
                        return;
                    }

                    try {
                        const response = await fetch('/api/claude/openai-key', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                            },
                            body: JSON.stringify({ api_key: this.openAiKeyInput })
                        });

                        if (response.ok) {
                            this.openAiKeyConfigured = true;
                            this.showOpenAiModal = false;
                            this.openAiKeyInput = '';
                            await this.startVoiceRecording();
                        } else {
                            this.showError('Failed to save API key');
                        }
                    } catch (err) {
                        console.error('Error saving API key:', err);
                        this.showError('Error saving API key');
                    }
                },

                handleSendClick(event) {
                    if (this.isRecording) {
                        event.preventDefault();
                        this.autoSendAfterTranscription = true;
                        this.stopVoiceRecording();
                        return false;
                    }
                    return true;
                },

                // ===== Claude usage rings =====

                // Same data as Settings > Usage (server caches it for 5 minutes)
                async claudeAccountsCall(method, url) {
                    this.claudeAccounts.busy = true;
                    this.claudeAccounts.error = '';
                    try {
                        const response = await fetch(url, {
                            method,
                            headers: {
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                            }
                        });
                        const data = await response.json().catch(() => ({}));
                        if (!response.ok || data.ok === false) {
                            this.claudeAccounts.error = data.error || 'Mislukt';
                            return false;
                        }
                        this.claudeAccounts.accounts = data.accounts || [];
                        this.claudeAccounts.pending_login = !!data.pending_login;
                        return true;
                    } catch (e) {
                        this.claudeAccounts.error = 'Geen verbinding';
                        return false;
                    } finally {
                        this.claudeAccounts.busy = false;
                    }
                },

                loadClaudeAccounts() {
                    return this.claudeAccountsCall('GET', '/api/claude-accounts');
                },

                async switchClaudeAccount(account) {
                    if (account.active || this.claudeAccounts.busy) return;
                    if (!confirm(`Wisselen naar ${account.email || account.label}?\n\nNieuwe beurten gebruiken dit account. Een chat die nu loopt maakt zijn beurt af op het huidige account.`)) return;
                    if (await this.claudeAccountsCall('POST', `/api/claude-accounts/${account.id}/switch`)) {
                        this.showClaudeUsage = false;
                        await this.fetchClaudeRings();
                    }
                },

                // Upload the other account's .credentials.json on /claude/auth (current one is kept)
                addClaudeAccount() {
                    window.location.href = '/claude/auth';
                },

                cancelAddClaudeAccount() {
                    return this.claudeAccountsCall('POST', '/api/claude-accounts/add/cancel');
                },

                async removeClaudeAccount(account) {
                    if (!confirm(`${account.label} verwijderen uit de lijst? Je kunt later opnieuw inloggen.`)) return;
                    await this.claudeAccountsCall('DELETE', `/api/claude-accounts/${account.id}`);
                },

                // One immediate refresh, without starting another 2-minute timer
                async refreshClaudeUsageNow() {
                    try {
                        const response = await fetch('/api/usage/claude-limits', { headers: { 'Accept': 'application/json' } });
                        const data = response.ok ? await response.json() : null;
                        if (data?.available) {
                            const win = (w) => w && w.utilization !== undefined && w.utilization !== null
                                ? { percent: Number(w.utilization), resets_at: w.resets_at } : null;
                            this.claudeUsage = { five_hour: win(data.five_hour), seven_day: win(data.seven_day), fetched_at: new Date().toISOString() };
                        }
                    } catch (e) {}
                },

                // Rings in the header: one per account when there are several, else the single ring
                claudeRingsToShow() {
                    if (this.claudeRings.length > 1) return this.claudeRings;
                    return [{ id: 'single', short: '', active: true, label: '', five_hour: this.claudeUsage.five_hour, seven_day: this.claudeUsage.seven_day }];
                },

                claudeRingTitle(ring) {
                    if (ring.id === 'single') return this.claudeUsageTitle();
                    const pct = (w) => w ? Math.round(w.percent) + '%' : '?';
                    const who = ring.email || ring.label;
                    return `${who}: 5 uur ${pct(ring.five_hour)}, week ${pct(ring.seven_day)}`
                        + (ring.active ? ' (actief, tik voor details)' : ' (tik om te wisselen)');
                },

                async fetchClaudeRings() {
                    try {
                        const response = await fetch('/api/claude-accounts/usage', { headers: { 'Accept': 'application/json' } });
                        if (!response.ok) return;
                        // A window whose reset time has passed is empty again (data may be older than the reset)
                        const win = (w) => w && w.utilization !== undefined && w.utilization !== null
                            ? { percent: (w.resets_at && new Date(w.resets_at) < new Date()) ? 0 : Number(w.utilization), resets_at: w.resets_at } : null;
                        this.claudeRings = ((await response.json()).accounts || []).map(a => ({
                            ...a, five_hour: win(a.five_hour), seven_day: win(a.seven_day)
                        }));
                        const active = this.claudeRings.find(r => r.active);
                        if (active && (active.five_hour || active.seven_day)) {
                            this.claudeUsage = { five_hour: active.five_hour, seven_day: active.seven_day, fetched_at: active.fetched_at || new Date().toISOString() };
                        }
                    } catch (e) {
                        // Offline: keep the last values
                    }
                },

                async refreshClaudeUsage() {
                    if (!document.hidden) {
                        await this.fetchClaudeRings();
                        try {
                            const response = await fetch('/api/usage/claude-limits', { headers: { 'Accept': 'application/json' } });
                            const data = response.ok ? await response.json() : null;
                            if (data?.available) {
                                const win = (w) => w && w.utilization !== undefined && w.utilization !== null
                                    ? { percent: Number(w.utilization), resets_at: w.resets_at } : null;
                                this.claudeUsage = { five_hour: win(data.five_hour), seven_day: win(data.seven_day), fetched_at: new Date().toISOString() };
                            }
                        } catch (e) {
                            // Offline: keep the last values
                        }
                    }
                    setTimeout(() => this.refreshClaudeUsage(), 120000);
                },

                // Color by percentage: green < 50, yellow 50-79, orange 80-94, red >= 95
                claudeUsageLevel(win) {
                    const p = win?.percent || 0;
                    return p >= 95 ? 'cu-crit' : p >= 80 ? 'cu-warn' : p >= 50 ? 'cu-mid' : 'cu-ok';
                },

                claudeUsageTitle() {
                    const u = this.claudeUsage;
                    const part = (label, w) => w ? `${label} ${Math.round(w.percent)}%` : null;
                    return ['Claude', part('5 uur', u.five_hour), part('week', u.seven_day)].filter(Boolean).join(' · ');
                },

                formatUsageReset(iso) {
                    if (!iso) return '';
                    const d = new Date(iso);
                    const now = new Date();
                    const time = d.toLocaleTimeString('nl-NL', { hour: '2-digit', minute: '2-digit' });
                    if (d.toDateString() === now.toDateString()) return 'vandaag ' + time;
                    return d.toLocaleDateString('nl-NL', { weekday: 'short', day: 'numeric', month: 'short' }) + ' ' + time;
                },

                formatUsageAge(iso) {
                    if (!iso) return '';
                    const minutes = Math.round((Date.now() - new Date(iso).getTime()) / 60000);
                    return minutes < 1 ? 'zojuist' : minutes + ' min geleden';
                },

                // ===== Theme =====

                setTheme(theme) {
                    const known = ['brutal-light', 'brutal-dark', 'glass', 'glass-warm', 'glass-light', 'glass-ultra', 'glass-graphite'];
                    this.theme = known.includes(theme) ? theme : 'classic';
                    try { localStorage.setItem('pd-theme', this.theme); } catch (e) {}
                    window.pdApplyTheme(this.theme);
                    document.querySelector('meta[name=theme-color]')?.setAttribute('content', window.pdThemeColor());
                },

                // ===== Sub-agents of this session =====

                async refreshSubagents() {
                    clearTimeout(this._subagentTimer);
                    const sessionId = this.currentSession?.id || null;
                    if (sessionId !== this._subagentSessionId) {
                        this._subagentSessionId = sessionId;
                        this.subagents = { running: 0, items: [] };
                        this.subagentOpen = {};
                        this.subagentFlash = false;
                    }
                    if (!sessionId) return;

                    if (!document.hidden) {
                        try {
                            const response = await fetch(`/api/sessions/${sessionId}/subagents`, { headers: { 'Accept': 'application/json' } });
                            if (response.ok && sessionId === this._subagentSessionId) {
                                const data = await response.json();
                                // One of this tab's sub-agents finished: show "Sub-agent klaar" for a moment
                                const uuid = this.currentConversationUuid;
                                const before = this.tabSubagents.running;
                                this.subagents = data;
                                if (uuid === this.currentConversationUuid && this.tabSubagents.running < before) {
                                    this.subagentFlash = true;
                                    setTimeout(() => { this.subagentFlash = false; }, 8000);
                                }
                                this._subagentFetchedAt = Date.now();
                            }
                        } catch (e) {
                            // Offline: try again on the next tick
                        }
                    }

                    const busy = this.subagents.running > 0 || this.showSubagentSheet;
                    this._subagentTimer = setTimeout(() => this.refreshSubagents(), busy ? 4000 : 15000);
                },

                async refreshRunningSubagents() {
                    if (!document.hidden) {
                        try {
                            const response = await fetch('/api/subagents/running', { headers: { 'Accept': 'application/json' } });
                            if (response.ok) this.runningSubagents = await response.json();
                        } catch (e) {
                            // Offline: keep the last known badges
                        }
                    }
                    setTimeout(() => this.refreshRunningSubagents(), 10000);
                },

                // ----- Sub-agent viewer (full history, live) -----

                openSubagentViewer(item) {
                    clearTimeout(this._subagentViewerTimer);
                    this.subagentViewer = { open: true, taskId: item.id, title: item.title, agent: item.agent, status: item.status,
                                            native: !!item.native, eventsUrl: item.events_url || null,
                                            streaming: false, duration: item.duration_seconds, items: [], cursor: 0,
                                            loading: true, stick: true, _fetchedAt: Date.now() };
                    this.loadSubagentEvents(true);
                },

                closeSubagentViewer() {
                    clearTimeout(this._subagentViewerTimer);
                    this.subagentViewer.open = false;
                },

                async loadSubagentEvents(reset = false) {
                    clearTimeout(this._subagentViewerTimer);
                    const v = this.subagentViewer;
                    const taskId = v.taskId;
                    if (!v.open || !taskId) return;
                    if (reset) {
                        v.items = []; v.cursor = 0;
                        this._svBlocks = {}; this._svTools = {}; this._svSeq = 0;
                    }
                    let more = false;
                    try {
                        const url = (v.eventsUrl || `/api/subagents/${taskId}/events`) + `?from=${v.cursor}`;
                        const response = await fetch(url, { headers: { 'Accept': 'application/json' } });
                        if (!response.ok) throw new Error(`HTTP ${response.status}`);
                        const data = await response.json();
                        if (taskId !== this.subagentViewer.taskId) return; // switched to another sub-agent
                        const wasRunning = v.status === 'running' || v.status === 'pending';
                        v.status = data.status; v.streaming = data.streaming; v.title = data.title; v.agent = data.agent;
                        v.duration = data.duration_seconds; v._fetchedAt = Date.now();
                        for (const event of data.events) this.applySubagentEvent(event);
                        v.cursor = data.next;
                        more = data.more;
                        // Finished meanwhile: reload once from the DB (complete, incl. the last turn)
                        if (wasRunning && !reset && !['running', 'pending'].includes(data.status)) {
                            return this.loadSubagentEvents(true);
                        }
                    } catch (e) {
                        // Network hiccup: retry on the next tick
                    } finally {
                        v.loading = false;
                    }
                    if (v.stick) this.$nextTick(() => { const el = this.$refs.subagentLog; if (el) el.scrollTop = el.scrollHeight; });
                    if (v.open && (more || ['running', 'pending'].includes(v.status))) {
                        this._subagentViewerTimer = setTimeout(() => this.loadSubagentEvents(), more ? 50 : 2000);
                    }
                },

                // Build the timeline from (compact) stream events
                applySubagentEvent(e) {
                    const v = this.subagentViewer;
                    const push = (item) => { item.key = ++this._svSeq; v.items.push(item); return v.items[v.items.length - 1]; };
                    const type = e.type || '';
                    const bi = e.block_index;
                    if (type === 'user') {
                        push({ kind: 'user', text: e.content || '', open: v.items.length > 0 });
                    } else if (type === 'thinking_start' || type === 'text_start') {
                        this._svBlocks[bi] = push({ kind: type === 'thinking_start' ? 'thinking' : 'text', text: '', open: false, done: false });
                    } else if (type === 'thinking_delta' || type === 'text_delta') {
                        const item = this._svBlocks[bi] || (this._svBlocks[bi] = push({ kind: type === 'thinking_delta' ? 'thinking' : 'text', text: '', open: false, done: false }));
                        item.text += e.content || '';
                    } else if (type === 'thinking_stop' || type === 'text_stop') {
                        const item = this._svBlocks[bi];
                        if (item) {
                            item.done = true;
                            // Redacted thinking (signature only): nothing to show
                            if (item.kind === 'thinking' && !item.text.trim()) v.items.splice(v.items.indexOf(item), 1);
                        }
                    } else if (type === 'tool_use_start') {
                        const item = push({ kind: 'tool', name: e.metadata?.tool_name || 'Tool', input: '', result: '', hasResult: false, isError: false, open: false });
                        this._svBlocks[bi] = item;
                        if (e.metadata?.tool_id) this._svTools[e.metadata.tool_id] = item;
                    } else if (type === 'tool_use_delta') {
                        const item = this._svBlocks[bi];
                        if (item && item.kind === 'tool') item.input += e.content || '';
                    } else if (type === 'tool_result') {
                        const item = this._svTools[e.metadata?.tool_id];
                        if (item) { item.result = e.content || ''; item.hasResult = true; item.isError = !!e.metadata?.is_error; }
                    } else if (type === 'error') {
                        push({ kind: 'end', text: 'Fout: ' + (e.metadata?.message || e.metadata?.error || e.content || 'onbekend'), error: true });
                    } else if (type === 'done' && e.metadata?.stop_reason === 'aborted') {
                        push({ kind: 'end', text: 'Gestopt', error: false });
                    }
                },

                subagentViewerMeta() {
                    this._subagentTick;
                    const v = this.subagentViewer;
                    const running = v.status === 'running' || v.status === 'pending';
                    const seconds = v.duration + (running && v._fetchedAt ? (Date.now() - v._fetchedAt) / 1000 : 0);
                    const label = { running: 'bezig', pending: 'start…', completed: 'klaar', failed: 'mislukt', cancelled: 'gestopt' }[v.status] || v.status;
                    const tools = v.items.filter(i => i.kind === 'tool').length;
                    return [v.agent, label + ' · ' + this.formatSubagentDuration(seconds), tools + ' tool-stappen'].join(' · ');
                },

                _toolInput(item) {
                    try { return JSON.parse(item.input || '{}'); } catch (e) { return null; }
                },

                toolArgSummary(item) {
                    const input = this._toolInput(item);
                    if (!input) {
                        const m = /"(?:file_path|path|command|pattern|url|query|description)"\s*:\s*"((?:[^"\\]|\\.)*)/.exec(item.input || '');
                        return m ? m[1] : '';
                    }
                    const path = input.file_path || input.path || input.notebook_path;
                    if (path) return path.split('/').pop();
                    let arg = input.command || input.pattern || input.url || input.query || input.description || input.prompt || '';
                    // "cd /some/dir && real command" -> "real command"
                    arg = String(arg).replace(/^\s*cd\s+\S+\s*&&\s*/, '');
                    return arg.replace(/\s+/g, ' ').slice(0, 160);
                },

                toolInputPretty(item) {
                    const input = this._toolInput(item);
                    if (!input) return item.input || '';
                    if (input.command && Object.keys(input).length <= 3) return input.command;
                    return JSON.stringify(input, null, 2);
                },

                // Live-ticking duration of the longest-running sub-agent
                // Sub-agents of the open chat tab (the pill and sheet are per tab; the
                // tab and session badges keep showing the whole session)
                get tabSubagents() {
                    const uuid = this.currentConversationUuid;
                    const items = (this.subagents.items || []).filter(i => !i.chat_uuid || i.chat_uuid === uuid);
                    const running = items.filter(i => i.status === 'running' || i.status === 'pending').length;
                    return { running, items, elsewhere: Math.max(0, (this.subagents.running || 0) - running) };
                },

                longestRunningSeconds() {
                    this._subagentTick; // re-evaluate every second
                    const extra = this._subagentFetchedAt ? (Date.now() - this._subagentFetchedAt) / 1000 : 0;
                    const running = this.tabSubagents.items.filter(i => i.status === 'running' || i.status === 'pending');
                    return running.length ? Math.max(...running.map(i => i.duration_seconds)) + extra : 0;
                },

                formatSubagentDuration(seconds) {
                    seconds = Math.max(0, Math.round(seconds));
                    if (seconds < 60) return seconds + 's';
                    if (seconds < 3600) return Math.floor(seconds / 60) + 'm ' + String(seconds % 60).padStart(2, '0') + 's';
                    return Math.floor(seconds / 3600) + 'u ' + Math.floor((seconds % 3600) / 60) + 'm';
                },

                subagentMeta(item) {
                    this._subagentTick;
                    const parts = [item.agent];
                    if (item.background) parts.push('achtergrond');
                    if (item.status === 'running' || item.status === 'pending') {
                        const extra = this._subagentFetchedAt ? (Date.now() - this._subagentFetchedAt) / 1000 : 0;
                        parts.push(this.formatSubagentDuration(item.duration_seconds + extra));
                    } else if (item.status === 'completed') {
                        parts.push('klaar in ' + this.formatSubagentDuration(item.duration_seconds));
                        if (item.delivered) parts.push('resultaat afgeleverd');
                    } else if (item.status === 'failed') {
                        parts.push('mislukt');
                    } else if (item.status === 'cancelled') {
                        parts.push('gestopt');
                    }
                    return parts.join(' · ');
                },

                async cancelSubagent(item) {
                    if (!confirm(`Sub-agent "${item.title}" stoppen?`)) return;
                    try {
                        const response = await fetch(`/api/subagents/${item.id}/cancel`, {
                            method: 'POST',
                            headers: { 'Accept': 'application/json' },
                        });
                        if (!response.ok) throw new Error(`HTTP ${response.status}`);
                        this.showToast('Sub-agent wordt gestopt');
                    } catch (e) {
                        this.showError('Stoppen mislukt: ' + e.message);
                    }
                    this.refreshSubagents();
                },

                // ===== Todo app =====

                openTodos() {
                    this.showAppTray = false;
                    this.showTodos = true;
                    window.dispatchEvent(new CustomEvent('todos-open'));
                },

                // ===== App Tray =====

                openAppTray() {
                    this.appTraySelected = null;
                    this.showAppTray = true;
                    this.loadAppTray();
                },

                // Tile click: apps with sub-links open their detail view, others navigate
                openAppTrayItem(item, event) {
                    if (item.links && item.links.length) {
                        event.preventDefault();
                        this.appTraySelected = item;
                        return;
                    }
                    if (!item.url.startsWith('/')) {
                        this.showAppTray = false;
                    }
                },

                async loadAppTray() {
                    this.appTrayLoading = true;
                    try {
                        const response = await fetch('/api/app-tray', { headers: { 'Accept': 'application/json' } });
                        if (response.ok) {
                            const json = await response.json();
                            this.appTrayItems = json.items || [];
                            this.appTrayTodo = json.todo || { open: 0, urgent: 0 };
                        }
                    } catch (e) {
                        // Offline: keep whatever was loaded before
                    } finally {
                        this.appTrayLoading = false;
                    }
                },

                // ===== Claude Code Remote Control =====

                get remoteControlAvailable() {
                    return !!this.currentConversationUuid
                        && (this.conversationProvider || this.provider) === 'claude_code'
                        && this.getScreen(this.activeScreenId)?.type === 'chat';
                },

                get remoteControlTitle() {
                    const rc = this.remoteControl;
                    if (rc.connected) return `Remote Control aan: "${rc.name}" in de Claude-app (Code) of ${rc.url}. Klik om uit te zetten.`;
                    if (rc.paused) return 'Remote Control gepauzeerd: PocketDev werkt aan deze chat. Start automatisch na dit antwoord.';
                    if (rc.enabled) return 'Remote Control verbindt…';
                    return 'Remote Control: verder in de Claude-app / claude.ai';
                },

                applyRemoteControlStatus(data, uuid) {
                    if (uuid !== this.currentConversationUuid) return; // Switched chats meanwhile
                    const prev = this.remoteControl;
                    const firstLoad = this._remoteControlUuid !== uuid;
                    this._remoteControlUuid = uuid;

                    if (!firstLoad) {
                        if (data.connected && !prev.connected) {
                            this.showToast(`Remote Control aan: open "${data.name}" in de Claude-app`);
                        }
                        // Mobile has no tooltip: explain the blue (paused) state once
                        if (data.paused && !prev.paused) {
                            this.showToast('Remote Control gepauzeerd: PocketDev werkt aan deze chat. Start vanzelf na het antwoord.');
                        }
                        if (data.error && data.error !== prev.error) {
                            this.showToast(data.error);
                        }
                    }

                    // Messages sent from the Claude app were imported: show them.
                    // While streaming, keep the old marker so the next poll reloads.
                    let importedAt = data.imported_at;
                    if (!firstLoad && data.imported_at && data.imported_at !== prev.imported_at) {
                        if (this.isStreaming) {
                            importedAt = prev.imported_at;
                        } else {
                            this.loadConversationForScreen(uuid);
                        }
                    }

                    this.remoteControl = { ...data, imported_at: importedAt, busy: false };

                    // Poll while on, or while a stop is still in progress
                    clearTimeout(this._remoteControlPoll);
                    if (data.enabled || data.running || importedAt !== data.imported_at) {
                        this._remoteControlPoll = setTimeout(() => this.refreshRemoteControl(), 4000);
                    }
                },

                async refreshRemoteControl() {
                    const uuid = this.currentConversationUuid;
                    if (uuid !== this._remoteControlUuid) {
                        clearTimeout(this._remoteControlPoll);
                        this._remoteControlUuid = null;
                        this.remoteControl = { enabled: false, running: false, paused: false, connected: false, url: null, name: null, error: null, imported_at: null, busy: false };
                    }
                    if (!uuid || !this.remoteControlAvailable) return;

                    try {
                        const response = await fetch(`/api/conversations/${uuid}/remote-control`);
                        if (!response.ok) return;
                        this.applyRemoteControlStatus(await response.json(), uuid);
                    } catch (e) {
                        // Network hiccup: next poll/toggle retries
                    }
                },

                async toggleRemoteControl() {
                    const uuid = this.currentConversationUuid;
                    if (!uuid || this.remoteControl.busy) return;
                    const enable = !this.remoteControl.enabled;
                    this.remoteControl.busy = true;

                    try {
                        const response = await fetch(`/api/conversations/${uuid}/remote-control`, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                            body: JSON.stringify({ enabled: enable }),
                        });
                        const data = await response.json();
                        if (!response.ok) throw new Error(data.error || data.message || `HTTP ${response.status}`);
                        this.applyRemoteControlStatus(data, uuid);
                        this.showToast(enable
                            ? 'Remote Control wordt gestart…'
                            : 'Remote Control uit: berichten uit de Claude-app worden geïmporteerd');
                    } catch (err) {
                        this.remoteControl.busy = false;
                        this.showError('Remote Control: ' + err.message);
                    }
                },

                get voiceButtonText() {
                    const spinnerSvg = '<svg class="animate-spin" style="width: 1em; height: 1em;" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" opacity="0.25"/><path d="M12 2a10 10 0 0 1 10 10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>';
                    // Icon only (no label) to leave room for the Remote Control toggle
                    if (this.isProcessing || this.waitingForFinalTranscript) return spinnerSvg;
                    if (this.isRecording) return '<i class="fa-solid fa-stop"></i>';
                    return '<i class="fa-solid fa-microphone"></i>';
                },

                get voiceButtonClass() {
                    if (this.isProcessing || this.waitingForFinalTranscript) return 'bg-gray-600/80 text-gray-300 cursor-not-allowed';
                    if (this.isRecording) return 'bg-rose-500/90 text-white hover:bg-rose-400';
                    return 'bg-violet-500/90 text-white hover:bg-violet-400';
                },

                // Auto-scroll textarea to show latest transcription
                scrollPromptToEnd() {
                    this.$nextTick(() => {
                        // Scroll all prompt textareas (both desktop and mobile exist in DOM)
                        this.$root.querySelectorAll('textarea[x-model="prompt"]').forEach(textarea => {
                            textarea.scrollTop = textarea.scrollHeight;
                        });
                    });
                },

                // Focus the prompt input (desktop only - on mobile it would trigger keyboard)
                focusPromptInput() {
                    // Skip on mobile to avoid keyboard popping up after voice transcription
                    if (this.windowWidth < 768) {
                        return;
                    }

                    // Find the visible textarea
                    const textareas = this.$root.querySelectorAll('textarea[x-model="prompt"]');
                    for (const textarea of textareas) {
                        // Check if visible (not display:none and has dimensions)
                        if (textarea.offsetParent !== null) {
                            textarea.focus();
                            return;
                        }
                    }
                },

                // ==================== Copy Conversation ====================

                async copyConversationToClipboard() {
                    if (this.messages.length === 0) {
                        this.showError('No conversation to copy');
                        return;
                    }

                    this.copyingConversation = true;

                    try {
                        const text = this.formatConversationForExport();
                        await navigator.clipboard.writeText(text);

                        // Brief visual feedback
                        setTimeout(() => {
                            this.copyingConversation = false;
                        }, 2000);
                    } catch (err) {
                        console.error('Failed to copy conversation:', err);
                        this.showError('Failed to copy conversation to clipboard');
                        this.copyingConversation = false;
                    }
                },

                formatConversationForExport() {
                    const lines = [];

                    // Header with conversation metadata
                    lines.push('# Chat Conversation Export');
                    lines.push(`**Exported:** ${new Date().toISOString()}`);
                    if (this.currentAgent) {
                        lines.push(`**Agent:** ${this.currentAgent.name}`);
                        lines.push(`**Provider:** ${this.getProviderDisplayName(this.currentAgent.provider)}`);
                        lines.push(`**Model:** ${this.model}`);
                    }
                    lines.push(`**Total Cost:** $${this.sessionCost.toFixed(4)}`);
                    lines.push(`**Total Tokens:** ${this.totalTokens.toLocaleString()}`);
                    lines.push('');
                    lines.push('---');
                    lines.push('');

                    // Format each message
                    for (const msg of this.messages) {
                        lines.push(this.formatMessageForExport(msg));
                        lines.push('');
                    }

                    return lines.join('\n');
                },

                formatMessageForExport(msg) {
                    const lines = [];
                    const timestamp = this.formatTimestamp(msg.timestamp);

                    switch (msg.role) {
                        case 'user':
                            lines.push(`## User [${timestamp}]`);
                            lines.push('');
                            lines.push(msg.content);
                            break;

                        case 'assistant':
                            lines.push(`## Assistant [${timestamp}]`);
                            if (msg.model) {
                                lines.push(`*Model: ${this.getModelDisplayName(msg.model)}*`);
                            }
                            if (msg.cost) {
                                lines.push(`*Cost: $${msg.cost.toFixed(4)}*`);
                            }
                            lines.push('');
                            lines.push(msg.content);
                            break;

                        case 'thinking':
                            lines.push(`## Thinking [${timestamp}]`);
                            if (msg.cost) {
                                lines.push(`*Cost: $${msg.cost.toFixed(4)}*`);
                            }
                            lines.push('');
                            lines.push('```');
                            lines.push(msg.content);
                            lines.push('```');
                            break;

                        case 'tool':
                            lines.push(`## Tool: ${msg.toolName} [${timestamp}]`);
                            if (msg.model) {
                                lines.push(`*Model: ${this.getModelDisplayName(msg.model)}*`);
                            }
                            if (msg.cost) {
                                lines.push(`*Cost: $${msg.cost.toFixed(4)}*`);
                            }
                            lines.push('');
                            lines.push('**Input:**');
                            lines.push('```json');
                            lines.push(this.formatToolInputForExport(msg.toolInput));
                            lines.push('```');
                            if (msg.toolResult) {
                                lines.push('');
                                lines.push('**Result:**');
                                lines.push('```');
                                lines.push(typeof msg.toolResult === 'string'
                                    ? msg.toolResult
                                    : JSON.stringify(msg.toolResult, null, 2));
                                lines.push('```');
                            }
                            break;

                        case 'system':
                            lines.push(`## System: ${msg.command || 'Info'} [${timestamp}]`);
                            lines.push('');
                            lines.push(msg.content);
                            break;

                        case 'empty-response':
                            lines.push(`## Assistant (No Content) [${timestamp}]`);
                            if (msg.cost) {
                                lines.push(`*Cost: $${msg.cost.toFixed(4)}*`);
                            }
                            break;

                        default:
                            lines.push(`## ${msg.role} [${timestamp}]`);
                            lines.push('');
                            lines.push(msg.content || '');
                    }

                    return lines.join('\n');
                },

                formatToolInputForExport(toolInput) {
                    if (!toolInput) return '';
                    try {
                        const input = typeof toolInput === 'string'
                            ? JSON.parse(toolInput)
                            : toolInput;
                        return JSON.stringify(input, null, 2);
                    } catch (e) {
                        return String(toolInput);
                    }
                }
            };
        }
    </script>
    <script>
        // Perf beacon, part 2: once per page load, report how long it took until the first
        // conversation was on screen (or the app was idle) to /api/perf-log (storage/logs/perf.log).
        (function () {
            const start = Date.now();
            const send = (reason) => {
                try {
                    const app = document.body._x_dataStack?.[0];
                    const nav = performance.getEntriesByType('navigation')[0] || {};
                    const api = performance.getEntriesByType('resource').filter((r) => r.name.includes('/api/'));
                    const conn = navigator.connection || {};
                    const data = {
                        reason,
                        device: /Mobi|Android|iPhone|iPad/i.test(navigator.userAgent) ? 'mobile' : 'desktop',
                        standalone: !!(window.pwaIsStandalone && window.pwaIsStandalone()),
                        width: window.innerWidth,
                        cpus: navigator.hardwareConcurrency || null,
                        memGb: navigator.deviceMemory || null,
                        net: conn.effectiveType || null,
                        rttMs: conn.rtt ?? null,
                        nav: nav.type || null,
                        ttfbMs: Math.round(nav.responseStart || 0),
                        htmlMs: Math.round(nav.responseEnd || 0),
                        htmlKb: Math.round((nav.transferSize || 0) / 1024),
                        dclMs: Math.round(nav.domContentLoadedEventEnd || 0),
                        loadMs: Math.round(nav.loadEventEnd || 0),
                        readyMs: Math.round(performance.now()),
                        longTasks: window.__pdPerf?.longTasks ?? null,
                        longTaskMs: Math.round(window.__pdPerf?.longTaskMs ?? 0),
                        apiCalls: api.length,
                        apiMaxMs: Math.round(Math.max(0, ...api.map((r) => r.duration))),
                        apiKb: Math.round(api.reduce((a, r) => a + (r.transferSize || 0), 0) / 1024),
                        messages: app?.messages?.length ?? null,
                        hasConversation: !!app?.currentConversationUuid,
                    };
                    const body = new FormData();
                    body.append('_token', document.querySelector('meta[name="csrf-token"]')?.content || '');
                    body.append('data', JSON.stringify(data));
                    navigator.sendBeacon('/api/perf-log', body);
                } catch (e) { /* never break the app for a measurement */ }
            };
            const check = () => {
                const app = document.body._x_dataStack?.[0];
                const waited = Date.now() - start;
                if (app && !app.loadingConversation && app.currentConversationUuid && app.messages?.length) {
                    // let the browser paint the messages first
                    return requestAnimationFrame(() => setTimeout(() => send('conversation'), 0));
                }
                if (waited > 60000) return send('timeout');
                if (app && !app.currentConversationUuid && !app.loadingConversation && waited > 8000) return send('no-conversation');
                setTimeout(check, 100);
            };
            window.addEventListener('load', check, { once: true });
        })();
    </script>
</body>
</html>

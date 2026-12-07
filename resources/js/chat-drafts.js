export function chatDrafts(options) {
    return {
        draftKey() {
            return 'vsg-chat-draft:' + options.userId + ':' + (options.storyId || 'new');
        },
        loadPrompt() {
            try {
                const key = this.draftKey();
                let saved = localStorage.getItem(key);
                if (saved === null) {
                    // Adopt an existing tab draft once; keep the old keys as backups.
                    const url = globalThis.window?.location?.href ? new URL(window.location.href) : null;
                    const tab = url?.pathname.endsWith('/image-studio')
                        ? 'images'
                        : url?.searchParams.get('tab') || 'page';
                    const tabs = [
                        ...new Set([
                            tab,
                            'page',
                            'visuals',
                            'inventory',
                            'story',
                            'images',
                            'characters',
                            'audio',
                            'video',
                        ]),
                    ];
                    saved = tabs.map((name) => localStorage.getItem(key + ':' + name)).find(Boolean) || '';
                    localStorage.setItem(key, saved);
                }
                this.prompt = saved;
            } catch {
                this.prompt = '';
            }
            this.$nextTick?.(() => window.dispatchEvent(new Event('textarea-refresh')));
        },
        savePrompt(value = this.prompt) {
            try {
                // Retain an empty value so old per-tab drafts cannot reappear after sending.
                localStorage.setItem(this.draftKey(), value || '');
            } catch {}
        },
        clearSentDraft(key, message) {
            try {
                if (localStorage.getItem(key) === message) localStorage.setItem(key, '');
            } catch {}
            if (this.draftKey() === key && this.prompt === message) this.prompt = '';
        },
    };
}

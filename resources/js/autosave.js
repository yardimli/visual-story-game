import { watchNotices } from './toasts.js';
export function studioAutosave(initialRevision, options = {}) {
    return {
        activePageId: options.pageId || null,
        activePosition: options.position || null,
        tab: 'page',
        revision: initialRevision,
        status: 'All changes saved',
        error: '',
        busy: false,
        pending: new Set(),
        timer: null,
        active: null,
        stopped: false,
        init() {
            watchNotices(this, { status: 'success', error: 'error' });
            window.vsgAutosave = this;
            this.$watch('revision', (revision) =>
                window.dispatchEvent(new CustomEvent('vsg-story-revision', { detail: { revision } })),
            );
            if (options.tabs) {
                const allowed = ['page', 'story', 'visuals', 'inventory', 'characters', 'audio', 'video'];
                const current = new URL(window.location.href).searchParams.get('tab');
                this.tab = allowed.includes(current) ? current : 'page';
                const sync = (tab) => {
                    if (!allowed.includes(tab)) return;
                    const url = new URL(window.location.href);
                    url.searchParams.set('tab', tab);
                    window.history.replaceState(null, '', url);
                    window.dispatchEvent(new CustomEvent('vsg-editor-tab', { detail: { tab } }));
                };
                sync(this.tab);
                this.$watch('tab', (tab) => {
                    sync(tab);
                    if (tab === 'page') this.scrollToActivePage();
                });
                if (this.tab === 'page') this.scrollToActivePage();
            }
            this.unload = (event) => {
                if (this.busy || this.pending.size || window.vsgFlags?.dirty || window.vsgFlags?.saving) {
                    event.preventDefault();
                    event.returnValue = '';
                }
            };
            window.addEventListener('beforeunload', this.unload);
            this.navigation = async (event) => {
                const link = event.target.closest('a[href]');
                if (
                    event.defaultPrevented ||
                    !link ||
                    event.ctrlKey ||
                    event.metaKey ||
                    event.shiftKey ||
                    link.target === '_blank' ||
                    !(
                        this.pending.size ||
                        this.busy ||
                        window.vsgSceneEditor?.dirty ||
                        window.vsgSceneEditor?.saving ||
                        window.vsgInventory?.dirty ||
                        window.vsgInventory?.saving ||
                        window.vsgFlags?.dirty ||
                        window.vsgFlags?.saving ||
                        window.vsgCharacters?.dirty ||
                        window.vsgCharacters?.saving
                    )
                )
                    return;
                event.preventDefault();
                if (await this.flush()) window.location.assign(link.href);
            };
            document.addEventListener('click', this.navigation);
        },
        destroy() {
            clearTimeout(this.timer);
            window.removeEventListener('beforeunload', this.unload);
            document.removeEventListener('click', this.navigation);
            delete window.vsgAutosave;
        },
        selectPage(id, position) {
            const changedPage = Number(id) !== Number(this.activePageId);
            this.activePageId = Number(id);
            this.activePosition = position;
            const url = new URL(window.location.href);
            url.searchParams.set('page', id);
            if (changedPage) url.searchParams.set('visual', '');
            window.history.replaceState(null, '', url);
        },
        scrollToActivePage() {
            this.$nextTick(() => {
                if (this.tab !== 'page' || !this.activePageId) return;
                const content = this.$el.querySelector('.story-editor-content');
                const page = content?.querySelector(`[data-page-id="${Number(this.activePageId)}"]`);
                if (!page) return;
                const top =
                    content.scrollTop +
                    page.getBoundingClientRect().top -
                    content.getBoundingClientRect().top -
                    content.clientTop;
                content.scrollTo({ top: Math.max(0, top - 16), behavior: 'instant' });
            });
        },
        async switchTab(next) {
            if (
                (next === this.tab && next !== 'characters') ||
                !['page', 'story', 'visuals', 'inventory', 'characters', 'audio', 'video'].includes(next)
            )
                return;
            if (!(await this.flush())) return;
            const url = new URL(window.location.href);
            url.searchParams.set('tab', next);
            if (next === 'characters') {
                url.searchParams.delete('character');
                url.searchParams.delete('character_set');
            }
            if (this.activePageId) url.searchParams.set('page', this.activePageId);
            if (this.activePageId !== options.pageId) url.searchParams.delete('visual');
            url.searchParams.delete('test');
            window.location.assign(url.href);
        },
        async navigatePage(id) {
            if (Number(id) === this.activePageId || !(await this.flush())) return;
            const url = new URL(window.location.href);
            url.searchParams.set('page', id);
            // An explicit page choice starts at its first scene, not the last visited page.
            url.searchParams.set('visual', '');
            url.searchParams.delete('test');
            window.location.assign(url.href);
        },
        async openImages() {
            if (!(await this.flush())) return;
            window.location.assign(options.imageBase + '/' + this.activePageId + '/image-studio');
        },
        async testActivePage() {
            if (this.activePageId !== options.pageId || !window.vsgSceneEditor) {
                if (await this.flush()) {
                    const url = new URL(window.location.href);
                    url.searchParams.set('tab', 'visuals');
                    url.searchParams.set('test', '1');
                    url.searchParams.set('page', this.activePageId);
                    if (this.activePageId !== options.pageId) url.searchParams.delete('visual');
                    window.location.assign(url.href);
                }
            } else window.vsgSceneEditor?.preparePreview();
        },
        changed(event) {
            const form = event.target.closest('form[data-autosave]');
            if (!form || !event.target.name || event.target.name === 'revision') return;
            this.pending.add(form);
            this.status = 'Unsaved changes';
            if (this.stopped) return;
            this.error = '';
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.flush(), 400);
        },
        async flush() {
            if (typeof window !== 'undefined' && window.vsgCharacters && !(await window.vsgCharacters.flush()))
                return false;
            if (typeof window !== 'undefined' && window.vsgInventory && !(await window.vsgInventory.flush()))
                return false;
            if (typeof window !== 'undefined' && window.vsgFlags && !(await window.vsgFlags.flush())) return false;
            const saved = await this.flushForms();
            return (
                saved &&
                (typeof window !== 'undefined' && window.vsgSceneEditor ? await window.vsgSceneEditor.flush() : true)
            );
        },
        async flushForms() {
            clearTimeout(this.timer);
            if (this.active) {
                await this.active;
                return this.pending.size && !this.stopped ? this.flushForms() : !this.error;
            }
            if (this.stopped) return false;
            this.active = this.drain();
            try {
                return await this.active;
            } finally {
                this.active = null;
            }
        },
        async drain() {
            while (this.pending.size) {
                const form = this.pending.values().next().value;
                if (!form.checkValidity()) {
                    this.error = 'Complete the required fields before changes can be saved.';
                    this.status = 'Not saved';
                    return false;
                }
                this.pending.delete(form);
                this.busy = true;
                this.status = 'Saving…';
                const body = new FormData(form);
                body.set('revision', this.revision);
                try {
                    const response = await fetch(form.action, {
                        method: 'POST',
                        body,
                        headers: { Accept: 'application/json' },
                    });
                    const result = await response.json();
                    if (!response.ok) {
                        if (result.errors?.revision || response.status !== 422) this.stopped = true;
                        throw new Error(
                            Object.values(result.errors ?? {})
                                .flat()
                                .join(' ') ||
                                result.message ||
                                'Save failed.',
                        );
                    }
                    if ('unavailable_text' in result)
                        window.dispatchEvent(
                            new CustomEvent('vsg-unavailable-text', {
                                detail: { text: result.unavailable_text, timeout: result.unavailable_timeout_ms },
                            }),
                        );
                    if (result.dialog_settings)
                        window.dispatchEvent(
                            new CustomEvent('vsg-dialog-settings', { detail: result.dialog_settings }),
                        );
                    if (result.ui_theme)
                        window.dispatchEvent(new CustomEvent('vsg-ui-theme', { detail: result.ui_theme }));
                    if (result.cursor_tooltips)
                        window.dispatchEvent(
                            new CustomEvent('vsg-cursor-tooltips', { detail: result.cursor_tooltips }),
                        );
                    this.revision = result.revision;
                    document.querySelectorAll('input[name="revision"]').forEach((field) => {
                        field.value = this.revision;
                    });
                    this.error = '';
                    this.status = 'All changes saved';
                } catch (error) {
                    this.pending.add(form);
                    if (!(error instanceof Error)) this.stopped = true;
                    // A lost response may have committed. Never retry with an uncertain revision.
                    if (error instanceof TypeError || error instanceof SyntaxError) this.stopped = true;
                    this.error = error.message || 'Save failed. Reload to check the saved version.';
                    this.status = 'Not saved';
                    return false;
                } finally {
                    this.busy = false;
                }
            }
            return true;
        },
        async submitAction(event) {
            event.preventDefault();
            if (await this.flush()) event.target.submit();
        },
    };
}

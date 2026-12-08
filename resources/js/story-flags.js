import { namedId } from './named-ids.js';
import { notify } from './toasts';
export function storyFlags(url) {
    return {
        highlightedFlag: null,
        highlightTimer: null,
        deletingFlag: null,
        flagUses: [],
        deleteFingerprint: '',
        deleteRevision: null,
        deleteBusy: false,
        deleteError: '',
        flags: [],
        revision: 1,
        dirty: false,
        saving: false,
        active: null,
        timer: null,
        loading: true,
        async init() {
            window.vsgFlags = this;
            try {
                const d = await this.request();
                this.flags = d.flags;
                this.revision = d.revision;
                this.publish();
            } catch (e) {
                notify(e.message, 'error');
            } finally {
                this.loading = false;
            }
        },
        destroy() {
            clearTimeout(this.highlightTimer);
            clearTimeout(this.timer);
            delete window.vsgFlags;
        },
        publish() {
            window.dispatchEvent(new CustomEvent('vsg-flags', { detail: this.flags }));
        },
        async request(body, path = '', method = null) {
            const r = await fetch(url + path, {
                method: method || (body ? 'PUT' : 'GET'),
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                ...(body ? { body: JSON.stringify(body) } : {}),
            });
            const d = await r.json();
            if (!r.ok)
                throw Error(
                    Object.values(d.errors || {})
                        .flat()
                        .join(' ') || d.message,
                );
            return d;
        },
        async requestDelete(flag) {
            if (this.deleteBusy) return;
            this.deleteBusy = true;
            this.deleteError = '';
            try {
                if (window.vsgSceneEditor && !(await window.vsgSceneEditor.flush())) return;
                if (!(await this.flush())) return;
                const d = await this.request(null, '/' + encodeURIComponent(flag.key) + '/uses');
                this.deletingFlag = { ...flag };
                this.flagUses = d.uses;
                this.deleteFingerprint = d.fingerprint;
                this.deleteRevision = d.revision;
                this.$refs.deleteFlagDialog.showModal();
            } catch (e) {
                notify(e.message, 'error');
            } finally {
                this.deleteBusy = false;
            }
        },
        async confirmDelete() {
            if (this.deleteBusy || !this.deletingFlag) return;
            this.deleteBusy = true;
            this.deleteError = '';
            try {
                const d = await this.request(
                    { revision: this.deleteRevision, fingerprint: this.deleteFingerprint },
                    '/' + encodeURIComponent(this.deletingFlag.key),
                    'DELETE',
                );
                this.highlightedFlag = null;
                this.flags = d.flags;
                this.revision = d.revision;
                this.dirty = false;
                this.publish();
                const editor = window.vsgSceneEditor;
                if (editor) {
                    const page = d.pages.find((p) => p.id === editor.editorPageId);
                    if (page) {
                        editor.document = page.document || { visuals: [] };
                        editor.revision = page.revision;
                    }
                    editor.previewPages = editor.previewPages.map((p) => ({
                        ...p,
                        visuals: d.pages.find((saved) => saved.id === p.id)?.document?.visuals || p.visuals,
                    }));
                    editor.inventoryItems = d.inventory_items;
                    editor.upgradePageLinks();
                }
                window.dispatchEvent(new CustomEvent('vsg-inventory', { detail: d.inventory_items }));
                this.$refs.deleteFlagDialog.close();
                notify('Flag and its uses removed.');
            } catch (e) {
                this.deleteError = e.message;
            } finally {
                this.deleteBusy = false;
            }
        },
        async add() {
            let n = 1;
            while (this.flags.some((f) => f.key === 'flag_' + n || f.label === 'New flag ' + n)) n++;
            this.flags.push({ key: await namedId('New flag ' + n), label: 'New flag ' + n, initial: false });
            this.changed();
            clearTimeout(this.highlightTimer);
            this.highlightedFlag = this.flags.length - 1;
            this.$nextTick(() => {
                const list = this.$refs.flagList,
                    row = list?.querySelector('[data-flag-row="' + this.highlightedFlag + '"]');
                if (!row) return;
                const reduced = globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
                list.scrollTo({
                    top: list.scrollTop + row.getBoundingClientRect().bottom - list.getBoundingClientRect().bottom + 8,
                    behavior: reduced ? 'instant' : 'smooth',
                });
                const input = row.querySelector('input');
                input?.focus({ preventScroll: true });
                input?.select();
                this.highlightTimer = setTimeout(() => (this.highlightedFlag = null), 2500);
            });
        },
        changed() {
            this.dirty = true;
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.flush(), 400);
        },
        async flush() {
            clearTimeout(this.timer);
            if (this.active) return this.active;
            if (!this.dirty) return true;
            this.active = this.save();
            const result = await this.active;
            this.active = null;
            return result;
        },
        async save() {
            this.saving = true;
            try {
                while (this.dirty) {
                    this.dirty = false;
                    const d = await this.request({
                        revision: this.revision,
                        flags: JSON.parse(JSON.stringify(this.flags)),
                    });
                    this.revision = d.revision;
                }
                this.publish();
                notify('Story flags saved.');
                return true;
            } catch (e) {
                this.dirty = true;
                notify(e.message, 'error');
                return false;
            } finally {
                this.saving = false;
            }
        },
    };
}

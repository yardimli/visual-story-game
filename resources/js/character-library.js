import { uploadImages } from './image-upload.js';
import { imageCatalog } from './image-catalog.js';
import { imageModelLabel, rememberedModel, rememberModel } from './model-preferences.js';

const clone = (value) => JSON.parse(JSON.stringify(value));

export function characterLibrary(options) {
    let saveInFlight = null;
    return {
        characters: [],
        assets: [],
        presets: [],
        defaultPrompt: '',
        defaultModifier: '',
        draft: null,
        setId: null,
        busy: false,
        batchRendering: false,
        loading: false,
        dirty: false,
        saving: false,
        editVersion: 0,
        autosaveTimer: null,
        disposed: false,
        error: '',
        notice: '',
        uploadProgress: '',
        speechModels: [],
        speechError: '',
        models: [],
        model: '',
        settings: {},
        selected: [],
        groups: ['Turnaround', 'Portraits', 'Expressions', 'Actions', 'Additional'],
        newSetName: '',
        newSetModifier: '',
        assetSearch: '',
        imageModelLabel,
        get currentSet() {
            return this.draft?.sets.find((s) => s.id === this.setId);
        },
        get endpoints() {
            return this.models.find((m) => m.id === this.model)?.imageEndpoints || [];
        },
        get parameterOptions() {
            const result = {};
            for (const key of ['quality', 'resolution', 'aspect_ratio', 'background']) {
                const caps = this.endpoints.map((e) => e.supported_parameters?.[key]);
                if (caps.length && caps.every((c) => c?.type === 'enum'))
                    result[key] = caps[0].values.filter((v) => caps.every((c) => c.values.includes(v)));
            }
            return result;
        },
        pending(view) {
            return ['queued', 'running', 'submitting'].includes(view?.status);
        },
        async init() {
            window.vsgCharacters = this;
            this.model = rememberedModel('vsg-image-model', options.model || '');
            await this.load();
            this.loadSpeechModels();
            try {
                this.models = (await imageCatalog()).models;
            } catch (error) {
                this.error = error.message;
            }
            this.timer = setInterval(() => {
                if (
                    !this.busy &&
                    !this.dirty &&
                    !document.hidden &&
                    this.characters.some(
                        (c) => this.pending(c.original) || c.sets.some((s) => s.views.some((v) => this.pending(v))),
                    )
                )
                    this.load(true);
            }, 5000);
            this.beforeUnload = (event) => {
                if (this.dirty || this.busy) {
                    event.preventDefault();
                    event.returnValue = '';
                }
            };
            window.addEventListener('beforeunload', this.beforeUnload);
        },
        destroy() {
            this.disposed = true;
            clearTimeout(this.autosaveTimer);
            clearInterval(this.timer);
            window.removeEventListener('beforeunload', this.beforeUnload);
            if (window.vsgCharacters === this) delete window.vsgCharacters;
        },
        changed(event = null) {
            // Search, render settings and new-set dialog fields are not saved character fields.
            if (
                event &&
                !/^(draft\.|currentSet\.|view\.)/.test(
                    event.target.getAttribute('x-model') || event.target.getAttribute('x-model.number') || '',
                )
            )
                return;
            if (!this.draft) return;
            this.editVersion++;
            this.dirty = true;
            this.notice = '';
            this.scheduleSave();
        },
        scheduleSave() {
            clearTimeout(this.autosaveTimer);
            if (this.disposed) return;
            this.autosaveTimer = setTimeout(async () => {
                if (this.busy || this.batchRendering) {
                    this.scheduleSave();
                    return;
                }
                await this.save();
            }, 500);
        },
        async loadSpeechModels() {
            if (!options.speechUrl) return;
            this.speechError = '';
            try {
                this.speechModels = (await this.request(options.speechUrl)).models;
            } catch (error) {
                this.speechError = error.message;
            }
        },
        get speechVoices() {
            return this.speechModels.find((m) => m.id === this.draft?.speech_model)?.supported_voices || [];
        },
        changeSpeechModel() {
            this.draft.speech_voice = this.speechVoices[0] || '';
            this.changed();
        },
        changeModel() {
            rememberModel('vsg-image-model', this.model);
            this.settings = {};
        },
        async request(path = '', method = 'GET', body) {
            const response = await fetch(path === options.speechUrl ? path : options.url + path, {
                method,
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Content-Type': 'application/json',
                },
                ...(body ? { body: JSON.stringify(body) } : {}),
            });
            const data = await response.json();
            if (!response.ok)
                throw new Error(
                    Object.values(data.errors || {})
                        .flat()
                        .join(' ') ||
                        data.message ||
                        'Character request failed.',
                );
            return data;
        },
        async load(silent = false) {
            if (this.loading) return;
            this.loading = true;
            try {
                const data = await this.request();
                this.characters = data.characters;
                this.assets = data.assets;
                this.presets = data.presets;
                this.defaultPrompt = data.default_prompt;
                this.defaultModifier = data.default_modifier;
                if (this.draft?.id && !this.dirty) {
                    const fresh = this.characters.find((c) => c.id === this.draft.id);
                    if (fresh) this.draft = clone(fresh);
                }
            } catch (error) {
                if (!silent) this.error = error.message;
            } finally {
                this.loading = false;
            }
        },
        makeSet(name, modifier = this.defaultModifier) {
            return { id: crypto.randomUUID(), name, modifier, views: clone(this.presets) };
        },
        async createCharacter() {
            if (!(await this.flush())) return;
            this.draft = {
                name: 'New character',
                full_name: '',
                speech_model: '',
                speech_voice: '',
                description: this.defaultPrompt,
                original: {},
                sets: [this.makeSet('Default')],
                revision: 0,
            };
            this.setId = this.draft.sets[0].id;
            this.selected = [];
            this.dirty = true;
            this.error = '';
            this.notice = '';
        },
        async openCharacter(character) {
            if (!(await this.flush())) return;
            this.draft = clone(character);
            this.setId = character.sets.length === 1 ? character.sets[0].id : null;
            this.selected = [];
            this.error = '';
            this.notice = '';
        },
        async overview() {
            if (await this.flush()) {
                this.draft = null;
                this.setId = null;
                this.selected = [];
            }
        },
        async chooseSet(set) {
            if (await this.flush()) {
                this.setId = set.id;
                this.selected = [];
            }
        },
        async showSets() {
            if (await this.flush()) {
                this.setId = null;
                this.selected = [];
            }
        },
        newSet() {
            this.newSetName = 'Appearance set ' + (this.draft.sets.length + 1);
            this.newSetModifier = this.defaultModifier;
            this.$refs.setDialog.showModal();
        },
        async addSet() {
            if (!this.newSetName.trim() || !this.newSetModifier.trim() || this.draft.sets.length >= 20) return;
            const set = this.makeSet(this.newSetName.trim(), this.newSetModifier.trim());
            this.draft.sets.push(set);
            this.setId = set.id;
            this.selected = [];
            this.dirty = true;
            this.$refs.setDialog.close();
            await this.save();
        },
        addPose() {
            if (this.currentSet.views.length >= 96) return;
            const number = this.currentSet.views.filter((v) => v.group === 'Additional').length + 1;
            this.currentSet.views.push({
                key: crypto.randomUUID(),
                label: 'Additional pose ' + number,
                group: 'Additional',
                prompt: 'Full-body walking pose, natural stride, hands and feet visible. Preserve this appearance set and the character identity. One character, plain light-grey background, soft even lighting, no text or collage.',
            });
            this.dirty = true;
        },
        cleanView(view) {
            const result = {};
            for (const key of ['key', 'label', 'group', 'prompt', 'asset_id', 'image_id'])
                if (view?.[key] != null) result[key] = view[key];
            // A rendered view is linked by its job; the resolved asset is presentation data.
            if (result.image_id) delete result.asset_id;
            return result;
        },
        async save() {
            clearTimeout(this.autosaveTimer);
            if (saveInFlight) {
                if (!(await saveInFlight)) return false;
                return this.dirty ? this.save() : true;
            }
            saveInFlight = this.persist();
            let saved;
            try {
                saved = await saveInFlight;
            } finally {
                saveInFlight = null;
            }
            return saved && this.dirty ? this.save() : saved;
        },
        async persist() {
            if (!this.draft || !this.dirty) return true;
            if (this.busy) return false;
            this.busy = true;
            this.saving = true;
            const version = this.editVersion;
            this.error = '';
            try {
                const original = this.draft.original || {};
                const data = await this.request(
                    this.draft.id ? '/' + this.draft.id : '',
                    this.draft.id ? 'PUT' : 'POST',
                    {
                        revision: this.draft.revision,
                        name: this.draft.name,
                        full_name: this.draft.full_name || null,
                        speech_model: this.draft.speech_model || null,
                        speech_voice: this.draft.speech_model ? this.draft.speech_voice : null,
                        description: this.draft.description,
                        original: original.image_id
                            ? { image_id: original.image_id }
                            : { asset_id: original.asset_id || null },
                        sets: this.draft.sets.map((set) => ({
                            id: set.id,
                            name: set.name,
                            modifier: set.modifier,
                            views: set.views.map((v) => this.cleanView(v)),
                        })),
                    },
                );
                Object.assign(this.draft, { id: data.id, revision: data.revision });
                this.dirty = this.editVersion !== version;
                if (!this.dirty) await this.load();
                this.notice = this.dirty ? '' : 'All changes saved.';
                if (this.dirty) this.scheduleSave();
                return true;
            } catch (error) {
                this.error = error.message;
                return false;
            } finally {
                this.busy = false;
                this.saving = false;
            }
        },
        async flush() {
            if ((this.busy && !this.saving) || this.batchRendering) return false;
            return this.save();
        },
        async render(view = null, batch = false) {
            if (this.busy || this.loading || (this.batchRendering && !batch)) return false;
            if (!this.model || !this.endpoints.length) {
                this.error = 'Choose an available image model first.';
                return false;
            }
            if (view && !this.draft.original?.asset_id) {
                this.error = 'Render or choose the original character image first.';
                return false;
            }
            const key = view?.key || 'original';
            if (!(await this.save())) return false;
            this.busy = true;
            this.error = '';
            this.notice = '';
            try {
                await this.request('/' + this.draft.id + '/render', 'POST', {
                    revision: this.draft.revision,
                    page_id: options.pageId,
                    set_id: view ? this.setId : null,
                    view_key: key,
                    model: this.model,
                    settings: Object.fromEntries(Object.entries(this.settings).filter(([, v]) => v)),
                    request_key: crypto.randomUUID(),
                });
                await this.load();
                this.notice = (view?.label || 'Original') + ' queued for rendering.';
                return true;
            } catch (error) {
                this.error = error.message;
                await this.load(true);
                return false;
            } finally {
                this.busy = false;
            }
        },
        async renderSelected() {
            if (this.busy || this.batchRendering || !this.selected.length) return;
            const keys = [...this.selected];
            this.batchRendering = true;
            try {
                for (const key of keys) {
                    const view = this.currentSet.views.find((v) => v.key === key);
                    if (!view || this.pending(view)) continue;
                    if (!(await this.render(view, true))) break;
                    this.selected = this.selected.filter((item) => item !== key);
                }
            } finally {
                this.batchRendering = false;
            }
        },
        async chooseOriginal(asset) {
            if (this.busy || this.pending(this.draft.original)) return;
            this.draft.original = { asset_id: asset.id, url: asset.url, status: 'ready' };
            this.dirty = true;
            this.$refs.assetDialog.close();
            await this.save();
        },
        async uploadOriginal(input) {
            if (this.busy || !input.files.length) return;
            this.busy = true;
            this.error = '';
            try {
                await uploadImages({
                    files: [input.files[0]],
                    url: options.uploadUrl,
                    role: 'character',
                    progress: (label) => {
                        this.uploadProgress = label;
                    },
                    uploaded: (assets) => {
                        this.assets.unshift(...assets);
                        this.draft.original = { asset_id: assets[0].id, url: assets[0].url, status: 'ready' };
                        this.dirty = true;
                    },
                });
            } catch (error) {
                this.error = error.message;
            } finally {
                this.busy = false;
                input.value = '';
            }
            await this.save();
        },
        async remove() {
            if (
                !this.draft?.id ||
                this.busy ||
                !confirm('Delete ' + this.draft.name + '? Existing images will be kept.')
            )
                return;
            this.busy = true;
            try {
                await this.request('/' + this.draft.id, 'DELETE', { revision: this.draft.revision });
                this.draft = null;
                this.dirty = false;
                this.setId = null;
                await this.load();
            } catch (error) {
                this.error = error.message;
            } finally {
                this.busy = false;
            }
        },
    };
}

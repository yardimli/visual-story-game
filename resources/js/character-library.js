import { namedId } from './named-ids.js';
import { uploadImages } from './image-upload.js';
import { imageCatalog } from './image-catalog.js';
import { imageModelLabel, rememberedModel, rememberModel } from './model-preferences.js';

const clone = (value) => JSON.parse(JSON.stringify(value));

export function characterLibrary(options) {
    const allocateId = options.allocateId || namedId;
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
        loading: false,
        dirty: false,
        saving: false,
        editVersion: 0,
        autosaveTimer: null,
        disposed: false,
        error: '',
        uploadProgress: '',
        speechModels: [],
        speechError: '',
        models: [],
        model: '',
        settings: {},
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
            for (const key of ['quality', 'resolution', 'background']) {
                const caps = this.endpoints.map((e) => e.supported_parameters?.[key]);
                if (caps.length && caps.every((c) => c?.type === 'enum'))
                    result[key] = caps[0].values.filter((v) => caps.every((c) => c.values.includes(v)));
            }
            return result;
        },
        get aspectRatios() {
            const caps = this.endpoints.map((e) => e.supported_parameters?.aspect_ratio);
            return caps.length && caps.every((c) => c?.type === 'enum')
                ? caps[0].values.filter((v) => caps.every((c) => c.values.includes(v)))
                : [];
        },
        ratioFor(view = null) {
            const desired =
                (view || this.draft?.original)?.aspect_ratio ||
                (view && ['Portraits', 'Expressions'].includes(view.group) ? '1:1' : '2:3');
            if (!this.aspectRatios.length || this.aspectRatios.includes(desired)) return desired;
            const value = (ratio) => {
                const [w, h] = ratio.split(':').map(Number);
                return w / h;
            };
            return (
                [...this.aspectRatios]
                    .filter((r) => Number.isFinite(value(r)))
                    .sort((a, b) => Math.abs(value(a) - value(desired)) - Math.abs(value(b) - value(desired)))[0] ||
                this.aspectRatios[0]
            );
        },
        setRatio(view, ratio) {
            (view || this.draft.original).aspect_ratio = ratio;
            this.changed();
        },
        recordImageRatio(view, image) {
            if (!image.naturalWidth || !image.naturalHeight) return;
            const ratio = image.naturalWidth / image.naturalHeight;
            const common = [
                '1:1',
                '2:3',
                '3:2',
                '3:4',
                '4:3',
                '9:16',
                '16:9',
                '4:5',
                '5:4',
                '1:2',
                '2:1',
                '1:3',
                '3:1',
                '21:9',
            ];
            view.display_ratio =
                common.find((r) => {
                    const [w, h] = r.split(':').map(Number);
                    return Math.abs(w / h - ratio) < 0.015;
                }) || ratio.toFixed(2) + ':1';
        },
        pending(view) {
            return ['queued', 'running', 'submitting'].includes(view?.status);
        },
        async init() {
            window.vsgCharacters = this;
            this.model = rememberedModel('vsg-image-model', options.model || '');
            await this.load();
            this.restoreSelection();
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
        syncSelection() {
            if (!globalThis.window?.location?.href || !window.history?.replaceState) return;
            const url = new URL(window.location.href);
            if (this.draft?.id) {
                url.searchParams.set('character', this.draft.id);
                url.searchParams.set('character_set', this.setId || 'all');
            } else {
                url.searchParams.delete('character');
                url.searchParams.delete('character_set');
            }
            window.history.replaceState(null, '', url);
        },
        restoreSelection() {
            if (!globalThis.window?.location?.href) return;
            const params = new URL(window.location.href).searchParams;
            const character = this.characters.find((c) => c.id === params.get('character'));
            if (!character) {
                this.syncSelection();
                return;
            }
            this.draft = clone(character);
            const set = character.sets.find((s) => s.id === params.get('character_set'));
            this.setId =
                set?.id ||
                (params.get('character_set') === 'all'
                    ? null
                    : character.sets.length === 1
                      ? character.sets[0].id
                      : null);
            this.syncSelection();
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
            this.scheduleSave();
        },
        scheduleSave() {
            clearTimeout(this.autosaveTimer);
            if (this.disposed) return;
            this.autosaveTimer = setTimeout(async () => {
                if (this.busy) {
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
        async makeSet(name, modifier = this.defaultModifier) {
            return { id: await allocateId(name), name, modifier, views: clone(this.presets) };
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
                sets: [await this.makeSet('Default')],
                revision: 0,
            };
            this.setId = this.draft.sets[0].id;
            this.dirty = true;
            this.error = '';
        },
        async openCharacter(character) {
            if (!(await this.flush())) return;
            this.draft = clone(character);
            this.setId = character.sets.length === 1 ? character.sets[0].id : null;
            this.error = '';
            this.syncSelection();
        },
        async overview() {
            if (await this.flush()) {
                this.draft = null;
                this.setId = null;
                this.syncSelection();
            }
        },
        async chooseSet(set) {
            if (await this.flush()) {
                this.setId = set.id;
                this.syncSelection();
            }
        },
        async showSets() {
            if (await this.flush()) {
                this.setId = null;
                this.syncSelection();
            }
        },
        newSet() {
            this.newSetName = 'Appearance set ' + (this.draft.sets.length + 1);
            this.newSetModifier = this.defaultModifier;
            this.$refs.setDialog.showModal();
        },
        async addSet() {
            if (!this.newSetName.trim() || !this.newSetModifier.trim() || this.draft.sets.length >= 20) return;
            const set = await this.makeSet(this.newSetName.trim(), this.newSetModifier.trim());
            this.draft.sets.push(set);
            this.setId = set.id;
            this.dirty = true;
            this.$refs.setDialog.close();
            await this.save();
        },
        async addPose() {
            if (this.currentSet.views.length >= 96) return;
            const number = this.currentSet.views.filter((v) => v.group === 'Additional').length + 1;
            this.currentSet.views.push({
                key: await allocateId('Additional pose ' + number),
                label: 'Additional pose ' + number,
                group: 'Additional',
                prompt: 'Full-body walking pose, natural stride, hands and feet visible. Preserve this appearance set and the character identity. One character, plain light-grey background, soft even lighting, no text or collage.',
            });
            this.changed();
        },
        cleanView(view) {
            const result = {};
            for (const key of ['key', 'label', 'group', 'prompt', 'asset_id', 'image_id', 'aspect_ratio'])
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
                        original: {
                            ...(original.image_id
                                ? { image_id: original.image_id }
                                : { asset_id: original.asset_id || null }),
                            ...(original.aspect_ratio ? { aspect_ratio: original.aspect_ratio } : {}),
                        },
                        sets: this.draft.sets.map((set) => ({
                            id: set.id,
                            name: set.name,
                            modifier: set.modifier,
                            views: set.views.map((v) => this.cleanView(v)),
                        })),
                    },
                );
                Object.assign(this.draft, { id: data.id, revision: data.revision });
                this.syncSelection();
                this.dirty = this.editVersion !== version;
                if (!this.dirty) await this.load();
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
            if (this.busy && !this.saving) return false;
            return this.save();
        },
        async render(view = null) {
            if (this.busy || this.loading) return false;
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
            try {
                await this.request('/' + this.draft.id + '/render', 'POST', {
                    revision: this.draft.revision,
                    page_id: options.pageId,
                    set_id: view ? this.setId : null,
                    view_key: key,
                    model: this.model,
                    settings: {
                        ...Object.fromEntries(
                            Object.entries(this.settings).filter(([k, v]) => k !== 'aspect_ratio' && v),
                        ),
                        ...(this.aspectRatios.length ? { aspect_ratio: this.ratioFor(view) } : {}),
                    },
                    request_key: crypto.randomUUID(),
                });
                await this.load();
                return true;
            } catch (error) {
                this.error = error.message;
                await this.load(true);
                return false;
            } finally {
                this.busy = false;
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
                this.syncSelection();
                await this.load();
            } catch (error) {
                this.error = error.message;
            } finally {
                this.busy = false;
            }
        },
    };
}

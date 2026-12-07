import { imageCategoryNavigation } from './image-category.js';
import { sendChatWithContextConfirmation } from './chat-context';
import { installEditorImageLoading } from './editor-image-loading';
import { runButtonAction } from './button-loading';

if (document.readyState === 'loading')
    document.addEventListener('DOMContentLoaded', () => installEditorImageLoading(), { once: true });
else installEditorImageLoading();
import { characterLibrary } from './character-library.js';
import { guiThemePreview } from './gui-theme.js';
import { storyCover } from './story-cover';
import { recoverChatMessages, fetchChatHistory, historyPollDelay } from './chat-history';
import { messageTime } from './chat-time.js';
import { storyVideo } from './story-video.js';
import { audioSettings, storySpeech, audioPreview } from './audio-settings';
import { storyAudio } from './story-audio.js';
import { chatDrafts } from './chat-drafts';
import { chatImages } from './chat-images';
import { storyFlags } from './story-flags';
import { inventoryLibrary } from './inventory-library';
import { readChatStream, streamingMessage } from './chat-stream';
import { pageDocument, companionResize } from './page-documents';
import { animatedDescription, hoverDescription } from './animated-description';
import { aiCallHistory } from './ai-call-history';
import { proposalReview, selectedLegacyProposal } from './proposal-review';
import { imageCatalog } from './image-catalog';
import { notify, watchNotices, toastCenter } from './toasts';
import './bootstrap';
import './textarea-autosize';

import Alpine from 'alpinejs';
import { sceneEditor } from './scene-editor';
import { studioAutosave } from './autosave';
import { proposalTargets, displayMessage } from './companion-proposals';
import { selectableModels, rememberedModel, rememberModel, modelLabel, imagePriceLabel } from './model-preferences';

window.Alpine = Alpine;
Alpine.magic(
    'busy',
    () => (button, action) =>
        runButtonAction(button, action).catch((error) => {
            notify(error?.message || 'The action could not be completed. Please try again.', 'error');
        }),
);
Alpine.magic('thumbnail', () => (url) => {
    if (!url || url.startsWith('data:') || url.startsWith('blob:')) return url;
    const image = new URL(url, window.location.origin);
    if (image.origin !== window.location.origin) return url;
    image.searchParams.set('thumbnail', '1');
    return image.href;
});
Alpine.data('characterLibrary', characterLibrary);
Alpine.data('guiThemePreview', guiThemePreview);
Alpine.data('storyCover', storyCover);
Alpine.data('storyFlags', storyFlags);
Alpine.data('inventoryLibrary', inventoryLibrary);
Alpine.data('aiCallHistory', aiCallHistory);
Alpine.data('toastCenter', toastCenter);
Alpine.data('proposalReview', proposalReview);
Alpine.data('studioAutosave', studioAutosave);
Alpine.data('sceneEditor', sceneEditor);
Alpine.data('pageDocument', pageDocument);
Alpine.data('companionResize', companionResize);
Alpine.data('animatedDescription', animatedDescription);
Alpine.data('hoverDescription', hoverDescription);

Alpine.data('modelPicker', (initial, modality = 'text') => ({
    modelLabel,
    imagePriceLabel,
    endpoints: [],
    pricingError: '',
    pricingLoading: false,
    pricingRequest: 0,
    models: [],
    selected: initial,
    error: '',
    sending: false,
    init() {
        watchNotices(this, { error: 'error', pricingError: 'error' });
        this.selected = rememberedModel(this.storageKey(), initial);
        this.$watch('selected', () => this.loadPricing());
        this.load();
    },
    storageKey() {
        return modality === 'text' ? 'vsg-writing-model' : 'vsg-image-model';
    },
    remember() {
        rememberModel(this.storageKey(), this.selected);
    },
    async loadPricing() {
        if (modality !== 'image') return;
        const request = ++this.pricingRequest;
        this.endpoints = [];
        this.pricingError = '';
        this.pricingLoading = false;
        if (!this.selected) return;
        this.pricingLoading = true;
        try {
            const data = await imageCatalog();
            if (request === this.pricingRequest) this.endpoints = data.endpoints[this.selected] || [];
        } catch (_) {
            if (request === this.pricingRequest) this.pricingError = 'Could not load image pricing. Please retry.';
        } finally {
            if (request === this.pricingRequest) this.pricingLoading = false;
        }
    },
    async load() {
        this.error = '';
        try {
            const data =
                modality === 'image'
                    ? await imageCatalog()
                    : await (async () => {
                          const response = await fetch('/ai/models?modality=text', {
                              headers: { Accept: 'application/json' },
                          });
                          if (!response.ok) throw new Error('Catalog unavailable');
                          return response.json();
                      })();
            const choice = this.selected;
            this.models = selectableModels(data.models, modality);
            this.$nextTick(() => {
                this.selected = this.models.some((m) => m.id === choice) ? choice : '';
                this.remember();
                this.loadPricing();
            });
        } catch (_) {
            this.error = 'Model catalog is unavailable. Reload to try again.';
        }
    },
}));

Alpine.data('creativeCompanion', (options) => ({
    ...chatDrafts(options),
    ...chatImages(options),
    modelLabel,
    displayMessage,
    streamingMessage,
    messageTime,
    messageClock: Date.now(),
    messages: recoverChatMessages([], { messages: options.messages, pending: options.pending || [] }),
    models: [],
    model: options.model,
    prompt: '',
    error: '',
    notice: '',
    sending: (options.pending || []).length > 0,
    requestInFlight: false,
    historyEtag: options.historyEtag || null,
    historyPollAt: 0,
    historyReady: false,
    historyLoading: false,
    historyDestroyed: false,
    waitingForResponse: false,
    applying: false,
    catalogError: false,
    remaining: options.remaining,
    deletingMessage: false,
    deleteMessageTarget: null,
    requestDeleteMessage(item) {
        if (this.sending || this.applying || !item.id || item.streaming) return;
        this.deleteMessageTarget = item;
        this.$refs.deleteChatMessage.showModal();
    },
    async deleteMessage() {
        const item = this.deleteMessageTarget;
        if (!item || this.deletingMessage || this.sending || this.applying) return;
        this.deletingMessage = true;
        this.error = '';
        try {
            const base = options.storyId ? options.changesBase : '/companion/messages';
            const response = await fetch(base + '/' + item.id, {
                method: 'DELETE',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
            });
            if (!response.ok) throw new Error('Could not delete this message. Reload and try again.');
            this.messages = this.messages.filter((m) => m.id !== item.id);
            this.$refs.deleteChatMessage.close();
            this.deleteMessageTarget = null;
            this.notice = 'Message deleted.';
        } catch (e) {
            this.error = e.message;
        } finally {
            this.deletingMessage = false;
        }
    },
    async init() {
        this.initDrafts();
        this.chatMessageListener = (event) => {
            const message = event.detail;
            if (message?.story_id === options.storyId && !this.messages.some((m) => m.id === message.id)) {
                this.messages.push(message);
                this.scroll();
            }
        };
        window.addEventListener('vsg-chat-message', this.chatMessageListener);
        watchNotices(this, { notice: 'success', error: 'error' });
        this.model = rememberedModel('vsg-writing-model', options.model);
        this.loadModels();
        this.historyListener = () => {
            this.messageClock = Date.now();
            if (!document.hidden) this.refreshHistory();
        };
        this.historyWakeListener = () => {
            if (!document.hidden) this.refreshHistory(true);
        };
        window.addEventListener('focus', this.historyWakeListener);
        document.addEventListener('visibilitychange', this.historyWakeListener);
        this.historyTimer = setInterval(this.historyListener, 3000);
        await this.refreshHistory();
        this.scroll();
    },
    destroy() {
        this.historyDestroyed = true;
        clearInterval(this.historyTimer);
        window.removeEventListener('focus', this.historyWakeListener);
        document.removeEventListener('visibilitychange', this.historyWakeListener);
        this.destroyDrafts();
        window.removeEventListener('vsg-chat-message', this.chatMessageListener);
    },
    async refreshHistory(force = false) {
        if (!options.history) {
            this.historyReady = true;
            return;
        }
        if (
            this.historyDestroyed ||
            document.hidden ||
            (!force && Date.now() < this.historyPollAt) ||
            this.historyLoading ||
            this.requestInFlight ||
            this.applying ||
            this.deletingMessage
        )
            return;
        this.historyLoading = true;
        let failed = false;
        try {
            const result = await fetchChatHistory(options.history, this.historyEtag);
            if (this.historyDestroyed || this.requestInFlight || this.applying || this.deletingMessage) return;
            this.historyEtag = result.etag;
            if (result.unchanged) {
                this.historyReady = true;
                if (this.error === 'Conversation history could not load. Reconnecting before sending.') this.error = '';
                return;
            }
            const data = result.data;
            const history = this.$refs.history;
            const follow = !this.historyReady || history.scrollHeight - history.scrollTop - history.clientHeight < 80;
            const messages = recoverChatMessages(this.messages, data);
            if (JSON.stringify(messages) !== JSON.stringify(this.messages)) {
                this.messages = messages;
                if (follow) this.scroll();
            }
            this.sending = data.pending.length > 0;
            this.remaining = data.remaining;
            this.historyReady = true;
            if (this.error === 'Conversation history could not load. Reconnecting before sending.') this.error = '';
        } catch (_) {
            failed = true;
            if (!this.historyReady) this.error = 'Conversation history could not load. Reconnecting before sending.';
        } finally {
            this.historyLoading = false;
            this.historyPollAt = Date.now() + historyPollDelay(this.sending, failed);
        }
    },
    remember() {
        rememberModel('vsg-writing-model', this.model);
    },
    scroll() {
        this.$nextTick(() => {
            this.$refs.history.scrollTop = this.$refs.history.scrollHeight;
        });
    },
    async loadModels() {
        this.catalogError = false;
        try {
            const response = await fetch('/ai/models', { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error();
            const choice = this.model;
            this.models = selectableModels((await response.json()).models);
            this.$nextTick(() => {
                this.model = this.models.some((m) => m.id === choice) ? choice : '';
                this.remember();
            });
        } catch (_) {
            this.catalogError = true;
            this.error = 'Model catalog unavailable. Reload models from AI settings.';
        }
    },
    draft() {
        const form = document.querySelector('[data-companion-form="create"]');
        return form
            ? Object.fromEntries(
                  ['title', 'premise', 'genre', 'page_count'].map((key) => [key, form.elements.namedItem(key).value]),
              )
            : {};
    },
    contextBytes: 0,
    contextConfirmation: null,
    confirmLargeContext(bytes) {
        this.contextBytes = bytes;
        return new Promise((resolve) => {
            this.contextConfirmation = resolve;
            this.$refs.contextDialog.showModal();
        });
    },
    resolveContextConfirmation(allow = false) {
        const resolve = this.contextConfirmation;
        this.contextConfirmation = null;
        this.$refs.contextDialog.close();
        resolve?.(allow);
    },
    compactContext() {
        window.alert('Not implemented yet.');
    },
    async send() {
        if (!this.historyReady || this.sending || !this.prompt.trim() || !this.model) return;
        this.requestInFlight = true;
        this.sending = true;
        this.waitingForResponse = true;
        this.error = '';
        this.notice = '';
        this.scroll();
        const message = this.prompt,
            sentDraftKey = this.draftKey(),
            attachmentIds = this.chatImageIds.map(Number);
        let streamingIndex = null;
        let accepted = false;
        const optimisticMessage = {
            id: 'local:' + crypto.randomUUID(),
            role: 'user',
            content: message,
            created_at: new Date().toISOString(),
        };
        this.savePrompt();
        this.messages.push(optimisticMessage);
        this.prompt = '';
        this.$nextTick(() => window.dispatchEvent(new Event('textarea-refresh')));
        this.scroll();
        try {
            if (window.vsgAutosave && !(await window.vsgAutosave.flush()))
                throw new Error('Resolve unsaved changes before sending a message.');
            const requestOptions = {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify({
                    stream: true,
                    message,
                    attachment_ids: attachmentIds,
                    model: this.model,
                    request_key: crypto.randomUUID(),
                    page_id: window.vsgAutosave?.activePageId || options.pageId,
                    image_visual_id: window.vsgSceneEditor?.generationMode
                        ? window.vsgSceneEditor.visual?.id
                        : undefined,
                    active_tab: window.vsgSceneEditor?.generationMode ? 'images' : window.vsgAutosave?.tab,
                    visual_id: window.vsgAutosave?.tab === 'visuals' ? window.vsgSceneEditor?.selected : undefined,
                    hotspot_id:
                        window.vsgAutosave?.tab === 'visuals'
                            ? window.vsgSceneEditor?.hotspotId || undefined
                            : undefined,
                    image_draft: window.vsgSceneEditor?.generationMode
                        ? { ...window.vsgSceneEditor.generationSnapshot(), references: attachmentIds }
                        : undefined,
                    image_settings: window.vsgSceneEditor?.generationMode ? window.vsgSceneEditor.settings : undefined,
                    reference_ids: attachmentIds,
                    form: this.draft(),
                }),
            };
            const response = await sendChatWithContextConfirmation(options.endpoint, requestOptions, async (bytes) => {
                this.waitingForResponse = false;
                const allow = await this.confirmLargeContext(bytes);
                this.waitingForResponse = allow;
                return allow;
            });
            if (!response) return;
            if (!response.ok) {
                const data = await response.json();
                throw new Error(
                    Object.values(data.errors ?? {})
                        .flat()
                        .join(' ') ||
                        data.message ||
                        'Request failed.',
                );
            }
            accepted = true;
            if (response.headers.get('Content-Type')?.includes('text/event-stream')) {
                this.messages.push({
                    id: 'stream:' + crypto.randomUUID(),
                    role: 'assistant',
                    content: '',
                    streaming: true,
                    created_at: new Date().toISOString(),
                });
                streamingIndex = this.messages.length - 1;
                this.waitingForResponse = false;
                this.clearSentDraft(sentDraftKey, message);
                this.scroll();
                await readChatStream(response, (event, data) => {
                    if (event === 'delta') {
                        this.messages[streamingIndex].content += data.text;
                        this.scroll();
                    }
                    if (event === 'complete') {
                        if (data.user_message) this.messages.splice(streamingIndex - 1, 1, data.user_message);
                        data.message.autoReview = true;
                        this.messages.splice(streamingIndex, 1, data.message);
                        this.remaining = data.remaining;
                        this.scroll();
                    }
                });
            } else {
                const data = await response.json();
                data.message.autoReview = true;
                const userIndex = this.messages.findIndex((item) => item.id === optimisticMessage.id);
                if (data.user_message && userIndex >= 0) this.messages.splice(userIndex, 1, data.user_message);
                this.messages.push(data.message);
                this.remaining = data.remaining;
                this.clearSentDraft(sentDraftKey, message);
            }
            this.$nextTick(() => window.dispatchEvent(new Event('textarea-refresh')));
            this.remember();
            this.scroll();
        } catch (e) {
            if (streamingIndex !== null && this.messages[streamingIndex]?.streaming) {
                const item = this.messages[streamingIndex];
                item.content = streamingMessage(item.content).text;
                item.streaming = false;
                item.interrupted = true;
            }
            this.error = e.message || 'Connection interrupted. Check your allowance before trying again.';
        } finally {
            if (!accepted) {
                this.messages = this.messages.filter((item) => item.id !== optimisticMessage.id);
                if (this.draftKey() === sentDraftKey && !this.prompt) this.prompt = message;
                this.$nextTick(() => window.dispatchEvent(new Event('textarea-refresh')));
            }
            this.requestInFlight = false;
            this.sending = false;
            this.waitingForResponse = false;
            await this.refreshHistory(true);
        }
    },
    async applyReviewed(item, chosen) {
        if (this.applying || !chosen.length) return;
        if (!item.proposal._review) {
            await this.fill({ ...item, proposal: selectedLegacyProposal(item.proposal, chosen) });
            return;
        }
        this.applying = true;
        this.error = '';
        try {
            if (window.vsgAutosave && !(await window.vsgAutosave.flush()))
                throw new Error('Resolve unsaved changes before applying this proposal.');
            const response = await fetch(options.changesBase + '/' + item.id + '/changes', {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify({ selected: chosen.map(Number) }),
            });
            const data = await response.json();
            if (!response.ok)
                throw new Error(
                    Object.values(data.errors ?? {})
                        .flat()
                        .join(' ') ||
                        data.message ||
                        'Could not apply changes.',
                );
            if (data.navigate) window.location.assign(imageCategoryNavigation(data.navigate, window.location.href));
            else window.location.reload();
        } catch (e) {
            this.error = e.message;
        } finally {
            this.applying = false;
        }
    },
    async fill(item) {
        this.notice = '';
        this.error = '';
        if (options.revision && item.revision !== (window.vsgAutosave?.revision ?? options.revision)) {
            this.error = 'This suggestion belongs to an older revision. Ask for an updated suggestion.';
            return;
        }
        const editor = window.vsgSceneEditor;
        if (item.proposal?._interaction) {
            try {
                if (window.vsgAutosave?.tab !== 'visuals' || !editor)
                    throw new Error('Open Scenes and select the original area to apply this suggestion.');
                const objectId = editor.applyInteractionProposal(item.proposal, options.pageId);
                if (!(await editor.flush())) return;
                if (objectId) {
                    const url = new URL(options.imageStudio, window.location.origin);
                    url.searchParams.set('visual', objectId);
                    window.location.assign(url.href);
                } else this.notice = 'Area description updated.';
            } catch (e) {
                this.error = e.message;
            }
            return;
        }
        if (editor?.generationMode) {
            const target = item.proposal?._image;
            const prompt = item.proposal?.pages?.find(
                (p) => Number(p.position) === Number(options.position),
            )?.scene_prompt;
            if (
                !target ||
                target.id !== editor.visual?.id ||
                target.revision !== editor.revision ||
                editor.dirty ||
                editor.saving
            ) {
                this.error = 'Select the original visual and ask for a fresh prompt suggestion before applying it.';
                return;
            }
            if (typeof prompt !== 'string' || prompt.length > 10000) {
                this.error = 'This suggestion has no valid image prompt.';
                return;
            }
            editor.visual.prompt = prompt;
            editor.changed();
            window.dispatchEvent(new Event('textarea-refresh'));
            this.notice = 'Image prompt applied and autosaving. Generate when you are ready.';
            return;
        }
        if (item.proposal?._image) {
            this.error = 'Open Image generation to apply this image prompt suggestion.';
            return;
        }
        const targets = proposalTargets(
            item.proposal,
            window.vsgAutosave?.activePageId || options.pageId,
            window.vsgAutosave?.activePosition || options.position,
        );
        let count = 0,
            tab = '';
        for (const [name, values, keys] of targets) {
            const form = document.querySelector(`[data-companion-form="${name}"]`);
            if (!form) continue;
            for (const key of keys) {
                const field = form.elements.namedItem(key),
                    value = values[key];
                if (!field || !['string', 'number'].includes(typeof value)) continue;
                field.value = value;
                field.dispatchEvent(new Event('input', { bubbles: true }));
                field.dispatchEvent(new Event('change', { bubbles: true }));
                count++;
                tab = name;
            }
        }
        if (count) {
            window.dispatchEvent(new CustomEvent('companion-filled', { detail: { tab } }));
            this.notice = options.pageId
                ? 'Changes applied. Autosave is saving your story and page fields.'
                : 'Form draft filled. Review it and press Create draft to save.';
        } else
            this.notice = 'Open the relevant story page or the dashboard to fill this suggestion. Nothing was changed.';
    },
}));

Alpine.data('modelCatalogReload', () => ({
    busy: false,
    async reload() {
        if (this.busy) return;
        this.busy = true;
        try {
            const [response] = await Promise.all([
                fetch('/ai/models?modality=text', { headers: { Accept: 'application/json' } }),
                imageCatalog(true),
            ]);
            if (!response.ok) throw new Error();
            window.dispatchEvent(new Event('vsg-models-reload'));
            notify('Model catalogs reloaded.');
        } catch (_) {
            notify('Could not reload model catalogs. Please try again.', 'error');
        } finally {
            this.busy = false;
        }
    },
}));
Alpine.data('storyAudio', storyAudio);
Alpine.data('storyVideo', storyVideo);
Alpine.data('audioSettings', audioSettings);
Alpine.data('storySpeech', storySpeech);
Alpine.data('audioPreview', audioPreview);
Alpine.start();

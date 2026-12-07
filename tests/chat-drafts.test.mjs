import test from 'node:test';
import assert from 'node:assert/strict';
import { chatDrafts } from '../resources/js/chat-drafts.js';
test('one draft follows every page and tab while isolating users and stories', () => {
    const prior = globalThis.localStorage;
    const values = new Map();
    globalThis.localStorage = {
        getItem: (k) => values.get(k) ?? null,
        setItem: (k, v) => values.set(k, v),
    };
    try {
        const make = (userId = 1, storyId = 2) => ({ ...chatDrafts({ userId, storyId }), prompt: '' });
        const d = make();
        d.prompt = 'Plan text';
        d.savePrompt();
        const nextPage = make();
        nextPage.loadPrompt();
        assert.equal(nextPage.prompt, 'Plan text');
        nextPage.prompt = 'Updated text';
        nextPage.savePrompt();
        const nextTab = make();
        nextTab.loadPrompt();
        assert.equal(nextTab.prompt, 'Updated text');
        nextTab.clearSentDraft(nextTab.draftKey(), 'Old message');
        assert.equal(nextTab.prompt, 'Updated text');
        for (const other of [make(2, 2), make(1, 3)]) {
            other.loadPrompt();
            assert.equal(other.prompt, '');
        }
        nextTab.clearSentDraft(nextTab.draftKey(), 'Updated text');
        const reload = make();
        reload.loadPrompt();
        assert.equal(reload.prompt, '');
    } finally {
        globalThis.localStorage = prior;
    }
});

test('legacy draft migration prioritizes the current tab and never resurrects sent drafts', () => {
    const prior = globalThis.localStorage,
        oldWindow = globalThis.window;
    const values = new Map([
        ['vsg-chat-draft:1:2:page', 'Plan'],
        ['vsg-chat-draft:1:2:images', 'Image prompt'],
    ]);
    globalThis.localStorage = { getItem: (k) => values.get(k) ?? null, setItem: (k, v) => values.set(k, v) };
    globalThis.window = { location: { href: 'https://example.test/stories/2/pages/3/image-studio' } };
    try {
        const d = { ...chatDrafts({ userId: 1, storyId: 2 }), prompt: '' };
        d.loadPrompt();
        assert.equal(d.prompt, 'Image prompt');
        d.clearSentDraft(d.draftKey(), 'Image prompt');
        d.loadPrompt();
        assert.equal(d.prompt, '');
        assert.equal(values.get('vsg-chat-draft:1:2:page'), 'Plan');
    } finally {
        globalThis.localStorage = prior;
        globalThis.window = oldWindow;
    }
});

test('draft storage failures do not stop chat', () => {
    const prior = globalThis.localStorage;
    globalThis.localStorage = {
        getItem() {
            throw Error();
        },
        setItem() {
            throw Error();
        },
        removeItem() {
            throw Error();
        },
    };
    try {
        const d = { ...chatDrafts({ userId: 1, storyId: 2 }), prompt: 'Text' };
        assert.doesNotThrow(() => {
            d.savePrompt();
            d.loadPrompt();
            d.clearSentDraft(d.draftKey(), 'Text');
        });
    } finally {
        globalThis.localStorage = prior;
    }
});

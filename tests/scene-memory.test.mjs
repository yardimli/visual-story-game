import test from 'node:test';
import assert from 'node:assert/strict';
import { sceneEditor } from '../resources/js/scene-editor.js';
import { studioAutosave } from '../resources/js/autosave.js';
import { rememberScene, rememberedScene } from '../resources/js/scene-memory.js';

test('scene memory restores across pages, honors links, and ignores missing scenes', () => {
    const previous = globalThis.window;
    const records = new Map();
    let redirected;
    globalThis.window = {
        localStorage: {
            getItem: (key) => records.get(key) ?? null,
            setItem: (key, value) => records.set(key, value),
            removeItem: (key) => records.delete(key),
        },
        location: {
            href: 'https://example.test/stories/4/edit?tab=visuals',
            replace: (url) => (redirected = new URL(url)),
        },
        history: { replaceState: (_state, _title, url) => (window.location.href = String(url)) },
    };
    try {
        const url = new URL(window.location.href);
        const pages = [
            { id: 12, visuals: [{ id: 'first', kind: 'scene' }] },
            { id: 13, visuals: [{ id: 'last', kind: 'scene' }] },
        ];
        rememberScene(url, 13, 'last');
        assert.deepEqual(rememberedScene(url, pages), { pageId: 13, visualId: 'last' });
        assert.equal(rememberedScene(new URL('https://example.test/stories/5/edit'), pages), null);
        const editor = sceneEditor({});
        editor.editorPageId = 12;
        editor.document = { visuals: pages[0].visuals };
        editor.previewPages = pages;
        assert.equal(editor.restoreVisual(), true);
        assert.equal(redirected.searchParams.get('page'), '13');
        assert.equal(redirected.searchParams.get('visual'), 'last');
        window.location.href = url.href + '&visual=first';
        editor.restoreVisual();
        assert.equal(editor.selected, 'first');
        assert.equal(rememberedScene(url, pages).visualId, 'first');
        const autosave = studioAutosave(1, { pageId: 12 });
        autosave.selectPage(12, 1);
        assert.equal(new URL(window.location.href).searchParams.get('visual'), 'first');
        rememberScene(url, 13, 'deleted');
        assert.equal(rememberedScene(url, pages), null);
        records.set('vsg:last-scene:4', 'invalid json');
        assert.equal(rememberedScene(url, pages), null);
        window.localStorage = null;
        assert.doesNotThrow(() => rememberScene(url, 12, 'first'));
        assert.equal(rememberedScene(url, pages), null);
    } finally {
        globalThis.window = previous;
    }
});

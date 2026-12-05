import test from 'node:test';
import assert from 'node:assert/strict';
import { sceneEditor } from '../resources/js/scene-editor.js';

test('uploaded images use normal cards and recreate from description plus the original reference', () => {
    const previous = globalThis.window;
    globalThis.window = {
        location: { href: 'https://example.test/images' },
        history: { replaceState() {} },
        dispatchEvent() {},
    };
    try {
        const editor = sceneEditor({ generationMode: true });
        editor.$nextTick = () => {};
        editor.assets = [{ id: 7, name: 'fox.png', url: '/assets/7', archived: false }];
        const job = {
            id: 12,
            uploaded: true,
            name: 'fox.png',
            status: 'completed',
            asset_ids: [7],
            references: [7],
            category: 'scene',
            prompt: 'A fox in snow.',
            model: '',
        };
        editor.jobs = [job];
        editor.model = 'image/model';
        editor.fillImageCard(job);
        assert.equal(editor.generationInput.prompt, 'A fox in snow.');
        assert.deepEqual(editor.references, ['7']);
        assert.equal(editor.model, 'image/model');
        assert.equal(editor.generationName, 'fox.png');
        assert.deepEqual(
            editor.visibleJobs.map((j) => j.id),
            [12],
        );
        editor.imageCategoryFilter = 'inventory';
        assert.equal(editor.visibleJobs.length, 0);
        editor.imageCategoryFilter = '';
        editor.assets[0].archived = true;
        assert.equal(editor.visibleJobs.length, 0);
        assert.equal(editor.archivedCount, 1);
        editor.showArchived = true;
        assert.equal(editor.visibleJobs.length, 1);
    } finally {
        globalThis.window = previous;
    }
});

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

test('caption retry updates the existing card and releases busy state after failure', async () => {
    const editor = sceneEditor({ writingModel: 'vision/model' });
    const asset = { id: 7, url: '/assets/7', caption: null };
    const job = { id: 12, asset_ids: [7], uploaded: true, prompt: '' };
    editor.assets = [asset];
    let calls = 0;
    editor.request = async (url, method, body) => {
        calls++;
        assert.equal(url, '/assets/7/caption');
        assert.equal(method, 'POST');
        assert.equal(body.model, 'vision/model');
        throw new Error('Network error');
    };
    await editor.retryCaption(job);
    assert.equal(editor.captioning[12], false);
    assert.match(editor.error, /Your image is still saved/);
    assert.equal(job.prompt, '');
    editor.request = async () => ({ caption: 'A new caption.' });
    await editor.retryCaption(job);
    assert.equal(editor.assets[0].caption, 'A new caption.');
    assert.equal(job.prompt, 'A new caption.');
    assert.equal(editor.captioning[12], false);
    editor.captioning[12] = true;
    await editor.retryCaption(job);
    assert.equal(calls, 1);
});

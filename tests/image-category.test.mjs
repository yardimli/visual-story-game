import test from 'node:test';
import assert from 'node:assert/strict';
import { sceneEditor } from '../resources/js/scene-editor.js';
import { imageCategoryNavigation } from '../resources/js/image-category.js';

test('AI navigation carries category within a story and marks its target for visibility', () => {
    const from = 'https://example.test/stories/2/pages/3/image-studio?category=characters';
    const url = new URL(imageCategoryNavigation('/stories/2/pages/4/image-studio?image=8', from));
    assert.equal(url.searchParams.get('category'), 'characters');
    assert.equal(url.searchParams.get('reveal'), '1');
    assert.equal(
        new URL(imageCategoryNavigation('/stories/9/pages/4/image-studio?image=8', from)).searchParams.has('category'),
        false,
    );
});

test('gallery restores category before rendering and reveals only mismatched AI targets', () => {
    const previous = globalThis.window;
    globalThis.window = {
        location: { href: 'https://example.test/stories/2/pages/3/image-studio?category=characters&image=8' },
        history: {
            state: null,
            replaceState(state, title, url) {
                window.location.href = String(url);
            },
        },
    };
    try {
        const editor = sceneEditor({ generationMode: true });
        editor.restoreImageCategory();
        editor.jobs = [
            { id: 1, category: 'characters', status: 'draft', asset_ids: [] },
            { id: 2, category: 'scene', status: 'draft', asset_ids: [] },
        ];
        assert.deepEqual(
            editor.visibleJobs.map((job) => job.id),
            [1],
        );
        editor.revealImageCategory(editor.jobs[0]);
        assert.equal(editor.imageCategoryFilter, 'characters');
        editor.revealImageCategory(editor.jobs[1]);
        assert.equal(editor.imageCategoryFilter, '');
        assert.equal(new URL(window.location.href).searchParams.has('category'), false);
        editor.imageCategoryFilter = 'scene';
        editor.syncImageCategory();
        assert.equal(new URL(window.location.href).searchParams.get('category'), 'scene');
        assert.equal(new URL(window.location.href).searchParams.get('image'), '8');
        assert.deepEqual(
            editor.visibleJobs.map((job) => job.id),
            [2],
        );
        assert.equal(editor.referencePickerOpen, false);
        assert.equal(editor.characterPickerOpen, false);
    } finally {
        globalThis.window = previous;
    }
});

test('chat image snapshot keeps the intended draft when selection changes during a response', () => {
    const editor = sceneEditor({ generationMode: true });
    editor.jobs = [
        { id: 7, page_id: 3, status: 'draft' },
        { id: 8, page_id: 3, status: 'completed' },
    ];
    editor.selectedImageId = 7;
    editor.generationInput = { prompt: 'Original request', video_prompt: '' };
    editor.references = ['2'];
    editor.settings = { quality: 'high' };
    const snapshot = editor.chatImageSnapshot();
    editor.selectedImageId = 8;
    editor.generationInput.prompt = 'Other image';
    editor.references.push('9');
    editor.settings.quality = 'low';
    assert.equal(snapshot.id, 7);
    assert.equal(snapshot.status, 'draft');
    assert.equal(snapshot.page_id, 3);
    assert.equal(snapshot.prompt, 'Original request');
    assert.deepEqual(snapshot.references, [2]);
    assert.equal(snapshot.settings.quality, 'high');
});

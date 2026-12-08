import test from 'node:test';
import assert from 'node:assert/strict';
import { namedId } from '../resources/js/named-ids.js';
import { sceneEditor } from '../resources/js/scene-editor.js';

test('browser allocator posts text, story and CSRF then uses the server ID', async (t) => {
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        assert.equal(url, '/named-ids');
        assert.deepEqual(JSON.parse(options.body), { text: 'Ingrid smiling', story_id: 8 });
        assert.equal(options.method, 'POST');
        return { ok: true, json: async () => ({ id: 'ingrid_smiling-023' }) };
    });
    assert.equal(await namedId('Ingrid smiling', 8), 'ingrid_smiling-023');
});
test('allocator failure never invents a local ID or creates a scene', async (t) => {
    t.mock.method(globalThis, 'fetch', async () => ({ ok: false, json: async () => ({ message: 'Please retry' }) }));
    const editor = sceneEditor({});
    editor.document = { visuals: [] };
    await assert.rejects(() => editor.add('scene', 'Hall'), /Please retry/);
    assert.deepEqual(editor.document.visuals, []);
});
test('slow area allocation stays with its original scene', async () => {
    let resolve;
    const editor = sceneEditor({ allocateId: () => new Promise((done) => (resolve = done)) });
    editor.document = {
        visuals: [
            { id: 'one', kind: 'scene', name: 'First', hotspots: [] },
            { id: 'two', kind: 'scene', name: 'Second', hotspots: [] },
        ],
    };
    editor.selected = 'one';
    editor.changed = () => {};
    editor.beginRename = () => {};
    const pending = editor.newHotspot();
    editor.selected = 'two';
    resolve('first-001');
    await pending;
    assert.equal(editor.document.visuals[0].hotspots[0].id, 'first-001');
    assert.equal(editor.document.visuals[1].hotspots.length, 0);
});

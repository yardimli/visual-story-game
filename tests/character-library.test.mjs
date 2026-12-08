let idSequence = 0;
import { sceneEditor } from '../resources/js/scene-editor.js';
import test from 'node:test';
import assert from 'node:assert/strict';
import { characterLibrary } from '../resources/js/character-library.js';

function library() {
    const state = characterLibrary({ allocateId: async text => `${text || "item"}-${++idSequence}`, pageId: 5 });
    state.defaultPrompt = 'Original character prompt';
    state.defaultModifier = 'Original outfit';
    state.presets = Array.from({ length: 25 }, (_, i) => ({
        key: 'view_' + i,
        label: 'View ' + i,
        group: i < 5 ? 'Turnaround' : i < 7 ? 'Portraits' : i < 13 ? 'Expressions' : 'Actions',
        prompt: 'Default pose prompt',
    }));
    return state;
}

test('single-set characters open directly, multiple sets open the chooser', async () => {
    const state = library();
    const one = { id: 'one', name: 'Mira', sets: [{ id: 'default', views: [] }] };
    await state.openCharacter(one);
    assert.equal(state.setId, 'default');
    const many = {
        id: 'many',
        name: 'Mira',
        sets: [
            { id: 'winter', views: [] },
            { id: 'summer', views: [] },
        ],
    };
    await state.openCharacter(many);
    assert.equal(state.setId, null);
    await state.chooseSet(many.sets[1]);
    assert.equal(state.currentSet.id, 'summer');
});

test('new characters and appearance sets start with editable independent presets without rendering', async () => {
    const state = library();
    await state.createCharacter();
    assert.equal(state.draft.sets.length, 1);
    assert.equal(state.currentSet.views.length, 25);
    assert.equal(state.draft.description, 'Original character prompt');
    state.currentSet.views[0].prompt = 'Edited';
    const another = await state.makeSet('Winter');
    assert.equal(another.views[0].prompt, 'Default pose prompt');
    assert.ok(another.views.every((v) => !v.image_id && !v.asset_id));
    await state.addPose();
    assert.equal(state.currentSet.views[25].label, 'Additional pose 1');
    assert.equal(state.currentSet.views[25].group, 'Additional');
});

test('saving strips resolved view metadata but retains prompts and job associations', async () => {
    const state = library();
    await state.createCharacter();
    state.draft.original = { image_id: 7, asset_id: 9, url: '/image', status: 'ready' };
    Object.assign(state.currentSet.views[0], { image_id: 8, asset_id: 10, url: '/image2', status: 'ready' });
    let payload;
    state.request = async (path, method, body) => {
        payload = body;
        return { id: 'new', revision: 1 };
    };
    state.load = async () => {};
    assert.equal(await state.save(), true);
    assert.deepEqual(payload.original, { image_id: 7 });
    assert.equal(payload.sets[0].views[0].image_id, 8);
    assert.equal(payload.sets[0].views[0].url, undefined);
    assert.equal(payload.sets[0].views[0].asset_id, undefined);
    assert.equal(payload.sets[0].views[0].prompt, 'Default pose prompt');
});

test('individual rendering submits only the requested pose and requires an original', async () => {
    const state = library();
    await state.createCharacter();
    state.model = 'model';
    state.models = [{ id: 'model', imageEndpoints: [{}] }];
    assert.equal(await state.render(state.currentSet.views[0]), false);
    assert.match(state.error, /original character image first/);
    state.draft.id = 'character';
    state.draft.original = { asset_id: 7 };
    state.dirty = false;
    const submitted = [];
    state.request = async (path, method, body) => {
        submitted.push({ path, body });
        return {};
    };
    state.load = async () => {};
    assert.equal(await state.render(state.currentSet.views[1]), true);
    assert.equal(submitted.length, 1);
    assert.equal(submitted[0].path, '/character/render');
    assert.equal(submitted[0].body.view_key, 'view_1');
    assert.equal(state.busy, false);
});

test('failed saves prevent navigating away from edited prompts', async () => {
    const state = library();
    await state.createCharacter();
    state.save = async () => false;
    const original = state.draft;
    await state.overview();
    assert.equal(state.draft, original);
    await state.openCharacter({ id: 'another', sets: [{ id: 'set' }] });
    assert.equal(state.draft, original);
});

test('character view selection uses the image draft references and keeps other selections', async () => {
    const editor = sceneEditor({ allocateId: async text => `${text || "item"}-${++idSequence}`,});
    editor.characters = [{ id: 'mira', views: [{ asset_id: 2 }, { asset_id: 3 }, { asset_id: null }] }];
    editor.references = ['1', '3'];
    assert.deepEqual(editor.characterReferenceIds, ['2', '3']);
    assert.equal(editor.selectedCharacterViews, 1);
    editor.references.push('2');
    assert.equal(editor.selectedCharacterViews, 2);
    assert.ok(editor.references.includes('1'));
});

test('editing a set keeps the saved character and preset definitions unchanged', async () => {
    const state = library();
    const character = {
        id: 'mira',
        name: 'Mira',
        sets: [{ id: 'set', views: [{ key: 'front', label: 'Front', prompt: 'Original' }] }],
    };
    await state.openCharacter(character);
    state.currentSet.views[0].prompt = 'Changed';
    state.draft.name = 'Someone else';
    assert.equal(character.name, 'Mira');
    assert.equal(character.sets[0].views[0].prompt, 'Original');
});

test('character speech model changes choose a compatible voice and can return to story defaults', async () => {
    const state = library();
    await state.createCharacter();
    state.speechModels = [{ id: 'model-a', supported_voices: ['voice-a', 'voice-b'] }];
    state.draft.speech_model = 'model-a';
    state.changeSpeechModel();
    assert.equal(state.draft.speech_voice, 'voice-a');
    let payload;
    state.request = async (path, method, body) => {
        payload = body;
        return { id: 'new', revision: 1 };
    };
    state.load = async () => {};
    await state.save();
    assert.equal(payload.speech_model, 'model-a');
    assert.equal(payload.speech_voice, 'voice-a');
    state.draft.speech_model = '';
    state.changeSpeechModel();
    await state.save();
    assert.equal(payload.speech_model, null);
    assert.equal(payload.speech_voice, null);
});

test('dialogue audio uses speaker defaults and otherwise inherits story voice settings', async () => {
    const editor = sceneEditor({ allocateId: async text => `${text || "item"}-${++idSequence}`,});
    editor.characters = [{ id: 'mira', speech_model: 'character-model', speech_voice: 'character-voice' }];
    editor.audioSettings = { voices: { scene: { model: 'story-model', voice: 'story-voice', instructions: 'Calm' } } };
    let args;
    globalThis.window = {
        vsgSpeech: {
            open: (...values) => {
                args = values;
            },
        },
    };
    await editor.createDialogAudio({ character_id: 'mira', text: 'Hello' });
    assert.deepEqual(args, [
        'Hello',
        'scene',
        { model: 'character-model', voice: 'character-voice', instructions: 'Calm' },
    ]);
    await editor.createDialogAudio({ character_id: null, text: 'Welcome' });
    assert.deepEqual(args, ['Welcome', 'scene', editor.audioSettings.voices.scene]);
});

test('adding any click area unchecks scene automatic advance', async () => {
    const editor = sceneEditor({ allocateId: async text => `${text || "item"}-${++idSequence}`,});
    editor.document = {
        visuals: [{ id: 'scene', kind: 'scene', hotspots: [], auto_advance: { enabled: true, delay_seconds: 1 } }],
    };
    editor.halted = true;
    editor.document.visuals[0].hotspots.push({ id: 'area' });
    editor.changed();
    assert.equal(editor.document.visuals[0].auto_advance.enabled, false);
    clearTimeout(editor.timer);
});

test('character input changes debounce into an automatic save without rendering', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const state = library();
    await state.createCharacter();
    const writes = [];
    state.request = async (path, method, body) => {
        writes.push(body);
        return { id: 'character', revision: writes.length };
    };
    state.load = async () => {};
    state.draft.name = 'Ingrid';
    state.changed();
    t.mock.timers.tick(300);
    state.draft.full_name = 'Ingrid Vale';
    state.changed();
    t.mock.timers.tick(499);
    assert.equal(writes.length, 0);
    t.mock.timers.tick(1);
    await state.flush();
    assert.equal(writes.length, 1);
    assert.equal(writes[0].full_name, 'Ingrid Vale');
    assert.equal(state.dirty, false);
    assert.equal(state.saving, false);
});

test('edits during a character save are retained and saved with the returned revision', async () => {
    const state = library();
    await state.createCharacter();
    let finish;
    const writes = [];
    state.request = async (path, method, body) => {
        writes.push(body);
        if (writes.length === 1)
            await new Promise((resolve) => {
                finish = resolve;
            });
        return { id: 'character', revision: writes.length, name: body.name };
    };
    state.load = async () => {};
    const saving = state.save();
    state.draft.name = 'Updated while saving';
    state.changed();
    finish();
    assert.equal(await saving, true);
    assert.equal(writes.length, 2);
    assert.equal(writes[1].revision, 1);
    assert.equal(writes[1].name, 'Updated while saving');
    assert.equal(state.draft.name, 'Updated while saving');
    assert.equal(state.dirty, false);
});

test('failed autosave keeps character edits available for retry', async () => {
    const state = library();
    await state.createCharacter();
    state.request = async () => {
        throw new Error('Network unavailable');
    };
    state.draft.name = 'Keep this name';
    assert.equal(await state.save(), false);
    assert.equal(state.dirty, true);
    assert.equal(state.draft.name, 'Keep this name');
    assert.equal(state.error, 'Network unavailable');
    state.request = async () => ({ id: 'character', revision: 1 });
    state.load = async () => {};
    assert.equal(await state.save(), true);
    assert.equal(state.dirty, false);
});

test('character and set selection survive refresh and preserve other URL parameters', async (t) => {
    const previous = globalThis.window;
    t.after(() => {
        globalThis.window = previous;
    });
    globalThis.window = {
        location: { href: 'https://example.test/story?tab=characters&page=7' },
        history: {
            replaceState(a, b, url) {
                window.location.href = String(url);
            },
        },
    };
    const state = library();
    const character = {
        id: 'mira',
        name: 'Mira',
        sets: [
            { id: 'summer', views: [] },
            { id: 'winter', views: [] },
        ],
    };
    await state.openCharacter(character);
    assert.equal(new URL(window.location.href).searchParams.get('character'), 'mira');
    await state.chooseSet(character.sets[1]);
    const restored = library();
    restored.characters = [character];
    restored.restoreSelection();
    assert.equal(restored.draft.id, 'mira');
    assert.equal(restored.setId, 'winter');
    assert.equal(new URL(window.location.href).searchParams.get('page'), '7');
    await restored.showSets();
    const chooser = library();
    chooser.characters = [character];
    chooser.restoreSelection();
    assert.equal(chooser.setId, null);
    await chooser.overview();
    assert.equal(new URL(window.location.href).searchParams.has('character'), false);
});

test('character ratios are per view, adapt to models and keep global quality and resolution', async () => {
    const state = library();
    await state.createCharacter();
    state.model = 'model';
    state.models = [
        {
            id: 'model',
            imageEndpoints: [
                {
                    supported_parameters: {
                        aspect_ratio: { type: 'enum', values: ['1:1', '2:3', '3:4'] },
                        quality: { type: 'enum', values: ['high'] },
                        resolution: { type: 'enum', values: ['2K'] },
                    },
                },
            ],
        },
    ];
    const full = state.currentSet.views[0],
        expression = state.currentSet.views[7];
    assert.equal(state.ratioFor(full), '2:3');
    assert.equal(state.ratioFor(expression), '1:1');
    assert.equal(state.parameterOptions.aspect_ratio, undefined);
    assert.deepEqual(state.parameterOptions.resolution, ['2K']);
    state.setRatio(full, '3:4');
    assert.equal(state.cleanView(full).aspect_ratio, '3:4');
    state.draft.id = 'character';
    state.draft.original = { asset_id: 7 };
    state.dirty = false;
    clearTimeout(state.autosaveTimer);
    state.settings = { quality: 'high', resolution: '2K', aspect_ratio: '1:1' };
    let payload;
    state.request = async (path, method, body) => {
        payload = body;
        return {};
    };
    state.load = async () => {};
    await state.render(full);
    assert.deepEqual(payload.settings, { quality: 'high', resolution: '2K', aspect_ratio: '3:4' });
    state.models[0].imageEndpoints = [{}];
    assert.deepEqual(state.aspectRatios, []);
    await state.render(full);
    assert.equal(payload.settings.aspect_ratio, undefined);
    state.recordImageRatio(full, { naturalWidth: 512, naturalHeight: 768 });
    assert.equal(full.display_ratio, '2:3');
});

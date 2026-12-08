let idSequence = 0;
import test from 'node:test';
import assert from 'node:assert/strict';
import { dialogScenes } from '../resources/js/dialog-scenes.js';
import { sceneEditor } from '../resources/js/scene-editor.js';
function player() {
    const scene = {
        id: 'talk',
        kind: 'scene',
        scene_type: 'dialog',
        dialog_frames: [
            { id: 'one', text: 'Hello', character_id: 'mira', sound_id: 7 },
            { id: 'two', text: 'Goodbye', character_id: 'mira' },
        ],
    };
    return {
        ...dialogScenes(),
        preview: true,
        previewId: 'talk',
        previewPageId: 1,
        editorPageId: 1,
        displayed: scene,
        document: { visuals: [scene, { id: 'next', kind: 'scene' }] },
        previewPages: [],
        characters: [{ id: 'mira', name: 'Mira' }],
        audioSounds: [{ id: 7 }],
        soundPlayer: {
            channel(name, sound) {
                this.last = sound;
            },
            speak(text) {
                this.text = text;
            },
        },
        stopNarration() {
            this.stopped = true;
        },
        transitionScene(id) {
            this.destination = id;
        },
        nextPreviewPage() {
            this.destination = 'page';
        },
    };
}
test('dialog auto advances, waits for audio, and proceeds to the next scene', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const p = player();
    p.beginDialogScene();
    assert.equal(p.dialogIndex, 0);
    assert.equal(p.dialogSpeaker(), 'Mira');
    assert.equal(p.soundPlayer.last.id, 7);
    p.narrationSpeaking = true;
    p.dialogFrameCompleted(p.dialogKey());
    t.mock.timers.tick(750);
    assert.equal(p.dialogIndex, 0);
    p.narrationSpeaking = false;
    t.mock.timers.tick(50);
    assert.equal(p.dialogIndex, 1);
    assert.equal(p.soundPlayer.text, 'Goodbye');
    p.dialogFrameCompleted(p.dialogKey());
    t.mock.timers.tick(750);
    assert.equal(p.destination, 'next');
});
test('fast forward holds current frame until a second click and stale completion cannot advance', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const p = player();
    p.beginDialogScene();
    const key = p.dialogKey();
    p.dialogFrameCompleted(key);
    p.holdDialogFrame();
    t.mock.timers.tick(1000);
    assert.equal(p.dialogIndex, 0);
    assert.equal(p.stopped, true);
    assert.equal(p.dialogHeld, true);
    p.nextDialogFrame();
    assert.equal(p.dialogHeld, false);
    assert.equal(p.dialogIndex, 1);
    p.dialogFrameCompleted(key);
    t.mock.timers.tick(1000);
    assert.equal(p.dialogIndex, 1);
    p.cancelDialogScene();
    t.mock.timers.tick(1000);
    assert.equal(p.dialogIndex, -1);
});
test('empty dialog waits for transition then moves to next page', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const p = player();
    p.document.visuals = [p.displayed];
    p.displayed.dialog_frames = [];
    p.sceneTransition = true;
    p.beginDialogScene();
    assert.equal(p.destination, undefined);
    p.sceneTransition = false;
    t.mock.timers.tick(50);
    assert.equal(p.destination, 'page');
});
test('dialog editor creates normal navigable scene with ordered frames and prevents drawing', async () => {
    const editor = sceneEditor({ allocateId: async text => `${text || "item"}-${++idSequence}`,});
    editor.document = { visuals: [] };
    editor.choose = function (id) {
        this.selected = id;
    };
    editor.changed = () => {};
    await editor.add('dialog', 'Talk');
    assert.equal(editor.visual.kind, 'scene');
    assert.equal(editor.visual.scene_type, 'dialog');
    await editor.addDialogFrame();
    await editor.addDialogFrame();
    const ids = editor.visual.dialog_frames.map((f) => f.id);
    editor.moveDialogFrame(1, -1);
    assert.deepEqual(
        editor.visual.dialog_frames.map((f) => f.id),
        ids.reverse(),
    );
    editor.toggleDrawing();
    assert.equal(editor.drawing, false);
});

test('speaker names and portrait placement retain defaults and honor scene settings', async () => {
    const p = player();
    p.dialogIndex = 0;
    p.characters[0].full_name = 'Mira Dawn';
    assert.equal(p.dialogSpeaker(), 'Mira');
    assert.equal(p.dialogNamePosition(), 'inside');
    assert.equal(p.dialogPortraitPosition(), 'left');
    p.displayed.dialog_layout = { name_format: 'full_name', name_position: 'label', portrait_position: 'right' };
    assert.equal(p.dialogSpeaker(), 'Mira Dawn');
    assert.equal(p.dialogNamePosition(), 'label');
    assert.equal(p.dialogPortraitPosition(), 'right');
    p.characters[0].full_name = '';
    assert.equal(p.dialogSpeaker(), 'Mira');
    p.displayed.dialog_layout.portrait_position = 'none';
    assert.equal(p.dialogPortraitPosition(), 'none');
    p.displayed.dialog_layout = {
        portrait_position: 'characters',
        characters: [{ character_id: 'mira', position: 'right' }],
    };
    assert.equal(p.dialogPortraitPosition(), 'right');
    p.displayed.dialog_frames[0].character_id = 'new-person';
    assert.equal(p.dialogPortraitPosition(), 'left');
});

test('portrait settings list only scene participants and newly added people default left', async () => {
    const editor = sceneEditor({ allocateId: async text => `${text || "item"}-${++idSequence}`,});
    editor.document = { visuals: [] };
    editor.choose = function (id) {
        this.selected = id;
    };
    editor.changed = () => {};
    await editor.add('dialog', 'Talk');
    editor.characters = [
        { id: 'mira', name: 'Mira' },
        { id: 'ren', name: 'Ren' },
        { id: 'unused', name: 'Unused' },
    ];
    editor.visual.dialog_frames = [{ character_id: 'mira' }, { character_id: 'mira' }];
    assert.deepEqual(
        editor.dialogParticipants().map((c) => c.id),
        ['mira'],
    );
    editor.setCharacterDialogPosition('mira', 'right');
    editor.visual.dialog_frames.push({ character_id: 'ren' });
    assert.deepEqual(
        editor.dialogParticipants().map((c) => c.id),
        ['mira', 'ren'],
    );
    assert.equal(editor.characterDialogPosition('ren'), 'left');
    assert.equal(editor.characterDialogPosition('mira'), 'right');
    editor.setCharacterDialogPosition('ren', 'none');
    assert.equal(editor.characterDialogPosition('ren'), 'none');
    editor.visual.dialog_frames = [{ character_id: 'ren' }];
    assert.deepEqual(
        editor.dialogParticipants().map((c) => c.id),
        ['ren'],
    );
});


test('dialog delay defaults to 750ms and starts after narration finishes', (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const p = player();
    p.beginDialogScene();
    p.narrationSpeaking = true;
    p.dialogFrameCompleted(p.dialogKey());
    t.mock.timers.tick(1000);
    assert.equal(p.dialogIndex, 0);
    p.narrationSpeaking = false;
    t.mock.timers.tick(50);
    t.mock.timers.tick(749);
    assert.equal(p.dialogIndex, 0);
    t.mock.timers.tick(1);
    assert.equal(p.dialogIndex, 1);
});

test('custom dialog delay is respected and holding cancels advancement', (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const p = player();
    p.displayed.dialog_delay_ms = 1200;
    p.beginDialogScene();
    p.dialogFrameCompleted(p.dialogKey());
    t.mock.timers.tick(1199);
    assert.equal(p.dialogIndex, 0);
    t.mock.timers.tick(1);
    assert.equal(p.dialogIndex, 1);
    p.dialogFrameCompleted(p.dialogKey());
    p.holdDialogFrame();
    t.mock.timers.tick(2000);
    assert.equal(p.dialogIndex, 1);
});

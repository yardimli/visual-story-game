import test from 'node:test';
import assert from 'node:assert/strict';
import { loopRange, watchLoop } from '../resources/js/video-loop.js';
import { gameRuntime } from '../resources/js/game-runtime.js';
import { sceneEditor } from '../resources/js/scene-editor.js';

test('loop bounds use full duration by default and safely handle replaced videos', () => {
    assert.deepEqual(loopRange({}, 6.75), { start: 0, end: 6.75 });
    assert.deepEqual(loopRange({ background_video_start: 0.5, background_video_end: 5.125 }, 6.75), {
        start: 0.5,
        end: 5.125,
    });
    assert.deepEqual(loopRange({ background_video_start: 8, background_video_end: 12 }, 6), { start: 0, end: 6 });
});

test('trimmed background loops return to the chosen start and exhaust their count', () => {
    const player = gameRuntime();
    player.preview = true;
    player.previewPageId = 1;
    player.previewId = 'scene';
    player.document = {
        visuals: [
            {
                id: 'scene',
                kind: 'scene',
                background_video_enabled: true,
                background_video_id: 'clip',
                background_video_start: 0.5,
                background_video_end: 4.125,
                background_video_loops: 2,
            },
        ],
    };
    player.videos = [{ id: 'clip', url: '/clip.mp4' }];
    player.prepareBackgroundVideo();
    const element = { dataset: { sceneKey: '1:scene' }, duration: 5, currentTime: 4.125, paused: false, pause() {} };
    player.backgroundVideoEnded(element);
    assert.equal(element.currentTime, 0.5);
    assert.equal(player.backgroundVideoLoops, 1);
    player.backgroundVideoEnded(element);
    assert.equal(player.backgroundVideo, null);
});

test('editor accepts millisecond timing, rejects reversed ranges, and clears end to full duration', () => {
    const editor = sceneEditor({});
    editor.document = { visuals: [{ id: 'scene', background_video_id: 'clip' }] };
    editor.selected = 'scene';
    editor.loopDurations.clip = 6;
    editor.changed = () => {};
    const input = {
        value: '00:500',
        setCustomValidity(message) {
            this.error = message;
        },
        reportValidity() {},
    };
    editor.setLoopTime('start', input);
    assert.equal(editor.visual.background_video_start, 0.5);
    input.value = '00:250';
    editor.setLoopTime('end', input);
    assert.ok(input.error);
    assert.equal(editor.visual.background_video_end, undefined);
    input.value = '05:125';
    editor.setLoopTime('end', input);
    assert.equal(editor.visual.background_video_end, 5.125);
    assert.equal(editor.loopTime(5.125), '05:125');
    input.value = '';
    editor.setLoopTime('end', input);
    assert.equal(editor.visual.background_video_end, null);
});

test('loop watcher avoids double counting ended events and removes its listeners', () => {
    const previousRequest = globalThis.requestAnimationFrame;
    const previousCancel = globalThis.cancelAnimationFrame;
    globalThis.requestAnimationFrame = () => 1;
    globalThis.cancelAnimationFrame = () => {};
    const listeners = new Map();
    const element = {
        duration: 5,
        currentTime: 0,
        paused: true,
        seeking: false,
        addEventListener: (name, handler) => listeners.set(name, handler),
        removeEventListener: (name) => listeners.delete(name),
    };
    let count = 0;
    try {
        const stop = watchLoop(
            element,
            () => ({ background_video_start: 0.5 }),
            () => {
                count++;
                element.currentTime = 0.5;
            },
        );
        element.paused = false;
        element.currentTime = 5;
        listeners.get('timeupdate')();
        listeners.get('ended')();
        assert.equal(count, 1);
        stop();
        assert.equal(listeners.size, 0);
    } finally {
        globalThis.requestAnimationFrame = previousRequest;
        globalThis.cancelAnimationFrame = previousCancel;
    }
});

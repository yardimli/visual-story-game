import test from 'node:test';
import assert from 'node:assert/strict';
import { sceneEditor } from '../resources/js/scene-editor.js';

test('retry updates one card in place, retaining the name and prompt', async () => {
    const editor = sceneEditor({ url: '/library' });
    const job = {
        id: 17,
        name: 'Forest-2',
        prompt: 'Original prompt',
        status: 'failed',
        retry_url: '/retry',
        error: 'Previous error',
        started_at: 'old',
    };
    editor.jobs = [job];
    editor.request = async (url) => {
        if (url === '/library') throw new Error('Offline refresh');
        assert.equal(editor.jobs.length, 1);
        assert.equal(editor.jobs[0].id, 17);
        assert.equal(job.status, 'submitting');
        return { id: 17, status: 'queued' };
    };
    await editor.retryImage(job);
    assert.equal(editor.jobs.length, 1);
    assert.equal(job.name, 'Forest-2');
    assert.equal(job.prompt, 'Original prompt');
    assert.equal(job.status, 'queued');
    assert.equal(job.started_at, null);
    assert.equal(job.error, null);
    assert.equal(editor.generating, false);
});

test('rejected retries restore the original failed card without adding a placeholder', async () => {
    const editor = sceneEditor({});
    const job = { id: 17, name: 'Forest', status: 'failed', retry_url: '/retry', error: 'Original failure' };
    editor.jobs = [job];
    editor.request = async () => {
        throw new Error('Storage blocked');
    };
    await editor.retryImage(job);
    assert.equal(editor.jobs.length, 1);
    assert.equal(job.status, 'failed');
    assert.equal(job.error, 'Original failure');
    assert.equal(editor.error, 'Storage blocked');
});

import test from 'node:test';
import assert from 'node:assert/strict';
import { uploadImages } from '../resources/js/image-upload.js';

test('uploads are sequential, use selected model, and report each upload and caption stage', async () => {
    const previous = Object.fromEntries(
        ['XMLHttpRequest', 'document', 'window', 'CustomEvent'].map((key) => [key, globalThis[key]]),
    );
    const sent = [],
        events = [],
        stages = [],
        saved = [];
    globalThis.document = { querySelector: () => ({ content: 'csrf' }) };
    globalThis.window = { dispatchEvent: (event) => events.push(event) };
    globalThis.CustomEvent = class {
        constructor(type, options) {
            this.type = type;
            this.detail = options.detail;
        }
    };
    globalThis.XMLHttpRequest = class {
        upload = {};
        open() {}
        setRequestHeader() {}
        send(body) {
            sent.push(body);
            this.upload.onload();
            this.status = 201;
            this.responseText = JSON.stringify({ assets: [{ id: sent.length, caption: 'Three sentences.' }] });
            this.onload();
        }
    };
    try {
        const files = ['a.png', 'b.png'].map((name) => new File(['image'], name, { type: 'image/png' }));
        await uploadImages({
            files,
            url: '/upload',
            model: 'selected/model',
            progress: (s) => stages.push(s),
            uploaded: (assets) => saved.push(...assets),
        });
        assert.deepEqual(
            saved.map((a) => a.id),
            [1, 2],
        );
        assert.match(stages[0], /Uploading #1 of 2/);
        assert.match(stages[1], /Captioning #1 of 2/);
        assert.match(stages[2], /Uploading #2 of 2/);
        assert.match(stages[3], /Captioning #2 of 2/);
        assert.equal(sent[0].get('model'), 'selected/model');
        assert.equal(events.length, 2);
        let attempts = 0;
        const mixedSaved = [],
            mixedStages = [];
        globalThis.XMLHttpRequest.prototype.send = function () {
            attempts++;
            this.upload.onload();
            this.status = 201;
            this.responseText = JSON.stringify({
                assets: [{ id: attempts, caption: attempts === 1 ? null : 'Caption.' }],
            });
            this.onload();
        };
        await uploadImages({
            files: [...files, ...files],
            url: '/upload',
            model: 'selected/model',
            progress: (stage) => mixedStages.push(stage),
            uploaded: (assets) => mixedSaved.push(...assets),
        });
        assert.equal(attempts, 4);
        assert.equal(mixedSaved.length, 4);
        assert.match(mixedStages.at(-1), /4 image\(s\) uploaded; 1 saved without an AI caption/);
        globalThis.XMLHttpRequest.prototype.send = function () {
            this.status = 422;
            this.responseText = JSON.stringify({ errors: { images: ['Storage unavailable.'] } });
            this.onload();
        };
        await assert.rejects(
            uploadImages({
                files,
                url: '/upload',
                progress() {},
                uploaded() {
                    assert.fail('Failed image should not be saved');
                },
            }),
            /#1 of 2.*Storage unavailable.*0 of 2 saved/,
        );
    } finally {
        for (const [key, value] of Object.entries(previous)) {
            if (value === undefined) delete globalThis[key];
            else globalThis[key] = value;
        }
    }
});

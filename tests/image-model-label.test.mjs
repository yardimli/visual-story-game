import test from 'node:test';
import assert from 'node:assert/strict';
import { imageModelLabel } from '../resources/js/model-preferences.js';
test('image labels show token units and image price ranges', () => {
    assert.equal(
        imageModelLabel({
            name: 'Image',
            imageEndpoints: [
                {
                    pricing: [
                        { billable: 'output_image', unit: 'image', cost_usd: 0.05 },
                        { billable: 'output_image', unit: 'image', cost_usd: 0.1 },
                    ],
                },
            ],
        }),
        'Image (output image $0.05–$0.1/image)',
    );
    assert.equal(
        imageModelLabel({
            name: 'Image',
            imageEndpoints: [
                {
                    pricing: [
                        { billable: 'input_text', unit: 'token', cost_usd: 0.000005 },
                        { billable: 'output_image', unit: 'token', cost_usd: 0.00003 },
                    ],
                },
            ],
        }),
        'Image (input text $5/1M tokens; output image $30/1M tokens)',
    );
});

test('image model defaults to Sunburst only when no model has been selected', async () => {
    const { rememberedModel } = await import('../resources/js/model-preferences.js');
    const prior = globalThis.localStorage;
    try {
        globalThis.localStorage = { getItem: () => null };
        assert.equal(rememberedModel('vsg-image-model'), 'openai/gpt-image-2.6-sunburst');
        assert.equal(rememberedModel('vsg-image-model', 'story-model'), 'story-model');
        globalThis.localStorage = { getItem: () => 'selected-model' };
        assert.equal(rememberedModel('vsg-image-model'), 'selected-model');
    } finally {
        globalThis.localStorage = prior;
    }
});

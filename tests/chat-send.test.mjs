import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
const source = readFileSync(new URL('../resources/js/app.js', import.meta.url), 'utf8');
const method = source.slice(source.indexOf('    async send() {'), source.indexOf('    async applyReviewed('));

test('send displays user message before response and reconciles without duplication', async () => {
    const previous = { window: globalThis.window, document: globalThis.document };
    globalThis.window = { dispatchEvent() {} };
    globalThis.document = { querySelector: () => ({ content: 'csrf' }) };
    try {
        let resolve;
        const pending = new Promise((done) => {
            resolve = done;
        });
        const { send } = new Function('options', 'sendChatWithContextConfirmation', `return ({${method}})`)(
            { endpoint: '/chat' },
            () => pending,
        );
        const chat = {
            historyReady: true,
            sending: false,
            prompt: 'Hello',
            model: 'model',
            chatImageIds: [],
            messages: [],
            draftKey: () => 'draft',
            savePrompt() {},
            clearSentDraft() {},
            scroll() {},
            draft: () => ({}),
            $nextTick: (fn) => fn(),
            remember() {},
            async refreshHistory() {},
        };
        const sending = send.call(chat);
        assert.equal(chat.messages.length, 1);
        assert.equal(chat.messages[0].content, 'Hello');
        assert.equal(chat.prompt, '');
        assert.equal(chat.sending, true);
        resolve(
            new Response(
                JSON.stringify({
                    user_message: { id: 1, role: 'user', content: 'Hello' },
                    message: { id: 2, role: 'assistant', content: 'Hi' },
                }),
                { headers: { 'Content-Type': 'application/json' } },
            ),
        );
        await sending;
        assert.deepEqual(
            chat.messages.map((m) => m.id),
            [1, 2],
        );
        assert.equal(chat.sending, false);

        const rejected = new Function('options', 'sendChatWithContextConfirmation', `return ({${method}})`)(
            { endpoint: '/chat' },
            async () => null,
        );
        chat.prompt = 'Cancelled';
        await rejected.send.call(chat);
        assert.equal(chat.prompt, 'Cancelled');
        assert.equal(chat.messages.length, 2);
    } finally {
        for (const [key, value] of Object.entries(previous)) {
            if (value === undefined) delete globalThis[key];
            else globalThis[key] = value;
        }
    }
});

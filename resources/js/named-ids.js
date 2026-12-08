// IDs are allocated by Laravel; never manufacture a local fallback on failure.
export async function namedId(text = '', storyId = null) {
    storyId ??= globalThis.location?.pathname.match(/\/stories\/(\d+)/)?.[1] || null;
    const response = await fetch('/named-ids', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': globalThis.document?.querySelector('meta[name="csrf-token"]')?.content || '',
        },
        body: JSON.stringify({ text, story_id: storyId }),
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.message || 'Could not allocate an ID. Please try again.');
    if (typeof data.id !== 'string' || !/^[a-z0-9_]{1,20}-[0-9]{3,15}$/.test(data.id))
        throw new Error('The server returned an invalid ID.');
    return data.id;
}

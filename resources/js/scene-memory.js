function storageKey(url) {
    const story = url.pathname.match(/\/stories\/(\d+)(?:\/|$)/)?.[1];
    return story ? `vsg:last-scene:${story}` : null;
}

export function rememberScene(url, pageId, visualId) {
    try {
        const key = storageKey(url);
        if (key && pageId && visualId) window.localStorage.setItem(key, JSON.stringify({ pageId, visualId }));
    } catch {
        // Storage may be disabled; URL-based selection still works.
    }
}

export function rememberedScene(url, pages) {
    if (url.searchParams.has('visual')) return null;
    try {
        const key = storageKey(url);
        if (!key) return null;
        const saved = JSON.parse(window.localStorage.getItem(key));
        const page = pages.find((page) => Number(page.id) === Number(saved?.pageId));
        if (page?.visuals?.some((scene) => scene.kind === 'scene' && scene.id === saved.visualId)) return saved;
        window.localStorage.removeItem(key);
    } catch {
        // Ignore unavailable storage and malformed records.
    }
    return null;
}

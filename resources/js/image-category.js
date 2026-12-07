// Carry the active gallery filter through AI navigation within the same story.
export function imageCategoryNavigation(destination, current) {
    const url = new URL(destination, current);
    const from = new URL(current);
    const story = (path) => path.match(/\/stories\/(\d+)(?:\/|$)/)?.[1];
    if (
        url.origin === from.origin &&
        story(url.pathname) &&
        story(url.pathname) === story(from.pathname) &&
        url.pathname.endsWith('/image-studio')
    ) {
        if (!url.searchParams.has('category') && from.searchParams.has('category'))
            url.searchParams.set('category', from.searchParams.get('category'));
        if (url.searchParams.has('image')) url.searchParams.set('reveal', '1');
    }
    return url.href;
}

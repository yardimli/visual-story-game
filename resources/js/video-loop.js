export function loopRange(settings, duration) {
    const length = Number.isFinite(duration) && duration > 0 ? duration : Infinity;
    const end = Math.min(length, Number(settings.background_video_end) || length);
    const start = Math.max(0, Number(settings.background_video_start) || 0);
    return start < end ? { start, end } : { start: 0, end: length };
}

// Check every animation frame, rather than relying on infrequent timeupdate events.
export function watchLoop(element, settings, completed) {
    let frame;
    const finish = () => {
        if (!element.seeking && element.currentTime >= loopRange(settings(), element.duration).end) completed();
    };
    const check = () => {
        if (element.paused) return;
        const range = loopRange(settings(), element.duration);
        if (!element.seeking && element.currentTime >= range.end) finish();
        else if (element.currentTime < range.start) element.currentTime = range.start;
    };
    const tick = () => {
        check();
        if (!element.paused) frame = requestAnimationFrame(tick);
    };
    const play = () => {
        cancelAnimationFrame(frame);
        tick();
    };
    const pause = () => cancelAnimationFrame(frame);
    element.addEventListener('play', play);
    element.addEventListener('pause', pause);
    element.addEventListener('timeupdate', check);
    element.addEventListener('ended', finish);
    if (!element.paused) play();
    return () => {
        pause();
        element.removeEventListener('play', play);
        element.removeEventListener('pause', pause);
        element.removeEventListener('timeupdate', check);
        element.removeEventListener('ended', finish);
    };
}

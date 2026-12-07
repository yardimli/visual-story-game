import { rememberedModel } from './model-preferences.js';
// Sequential requests give each image its own upload/caption progress and failure boundary.
export async function uploadImages({ files, url, model, role = 'scene', progress, uploaded }) {
    files = [...files];
    if (!files.length) return;
    if (
        files.some(
            (file) => file.size > 10 * 1024 * 1024 || !['image/png', 'image/jpeg', 'image/webp'].includes(file.type),
        )
    )
        throw new Error('Choose PNG, JPEG or WebP images no larger than 10 MB each.');
    const selectedModel = model || rememberedModel('vsg-writing-model');
    let withoutCaption = 0;
    for (const [index, file] of files.entries()) {
        const label = `#${index + 1} of ${files.length} · ${file.name}`;
        progress(`Uploading ${label}`);
        try {
            const data = await new Promise((resolve, reject) => {
                const xhr = new XMLHttpRequest();
                xhr.open('POST', url);
                xhr.setRequestHeader('Accept', 'application/json');
                xhr.setRequestHeader('X-CSRF-TOKEN', document.querySelector('meta[name="csrf-token"]').content);
                xhr.timeout = 300000;
                xhr.upload.onload = () => progress(`Captioning ${label}`);
                xhr.onerror = () => reject(new Error('Upload connection interrupted.'));
                xhr.ontimeout = () => reject(new Error('Captioning timed out. Reload the library before retrying.'));
                xhr.onload = () => {
                    let result;
                    try {
                        result = JSON.parse(xhr.responseText);
                    } catch {
                        reject(new Error('Upload failed. Please try again.'));
                        return;
                    }
                    if (xhr.status < 200 || xhr.status >= 300)
                        reject(
                            new Error(
                                Object.values(result.errors || {})
                                    .flat()
                                    .join(' ') ||
                                    result.message ||
                                    'Upload failed.',
                            ),
                        );
                    else resolve(result);
                };
                const body = new FormData();
                body.append('images[]', file);
                body.append('role', role);
                if (selectedModel) body.append('model', selectedModel);
                xhr.send(body);
            });
            if (data.remaining != null) window.dispatchEvent(new CustomEvent('vsg-credit', { detail: data.remaining }));
            withoutCaption += data.assets.filter((asset) => !asset.caption).length;
            await uploaded(data.assets);
            window.dispatchEvent(new CustomEvent('vsg-assets-uploaded', { detail: data.assets }));
        } catch (error) {
            progress('');
            throw new Error(
                `${label}: ${error.message} ${index} of ${files.length} saved; remaining images were not uploaded.`,
            );
        }
    }
    progress(
        withoutCaption
            ? `${files.length} image(s) uploaded; ${withoutCaption} saved without an AI caption. You can add descriptions manually.`
            : `${files.length} image(s) uploaded and captioned.`,
    );
}

import catalog from '../../comfyui/images.json';

export const comfyModels = Object.entries(catalog.models).map(([id, model]) => ({
    ...model,
    id,
    architecture: { output_modalities: ['image'] },
    imageEndpoints: [{
        supported_parameters: {
            resolution: { type: 'enum', values: model.resolutions },
            aspect_ratio: { type: 'enum', values: model.edit ? ['Source', ...catalog.ratios] : catalog.ratios },
        },
    }],
}));

export function comfyDefaults(id) {
    const model = catalog.models[id];
    return model ? { resolution: model.defaultResolution ?? model.resolutions[0], aspect_ratio: model.edit ? 'Source' : '1:1', enhancer: 'on' } : {};
}

export async function resizeReference(file, model) {
    if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type)) throw new Error('Choose PNG, JPEG or WebP.');
    const image = await createImageBitmap(file);
    try {
        const { width, height } = image;
        const pixels = model.inputMP * 1024 ** 2;
        const factor = Math.min(1, 2048 / Math.max(width, height), Math.sqrt(pixels / (width * height)));
        if (factor === 1 && file.size <= 10 * 1024 ** 2) return file;
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.floor(width * factor));
        canvas.height = Math.max(1, Math.floor(height * factor));
        const ctx = canvas.getContext('2d');
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(image, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/webp', 0.95));
        if (!blob) throw new Error('Could not resize ' + file.name);
        return new File([blob], file.name.replace(/\.[^.]+$/, '') + (blob.type === 'image/webp' ? '.webp' : '.png'),
            { type: blob.type });
    } finally {
        image.close();
    }
}

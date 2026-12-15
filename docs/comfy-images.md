# ComfyUI image generation

The Image tab uses the same authenticated worker and hub/relay setup described in [Video generation](video-generation.md). The image models use the API exports in `comfyui/` and the shared catalog in `comfyui/images.json`. The worker builds a fresh graph per job. Leave the original single-image exports intact.

## Deploy

Follow [S3 and CloudFront output setup](comfy-output-storage.md) on all three installations before restarting the worker.

1. Update the Ubuntu hub and each Laravel dev installation. Enable PHP GD with WebP support for large library references. Run `php artisan migrate --force`, `npm ci`, `npm run build`, `php artisan optimize:clear` and `php artisan queue:restart`. Allow enough memory for decoding large images and request capacity for reference uploads.
2. Keep the hub on `VIDEO_MODE=hub`. On the dev machine keep `VIDEO_MODE=relay`, the HTTPS hub URL and the existing relay token. Make sure the Laravel database worker consumes the `video` queue. Run `php artisan videos:sync` to resume outstanding transfers if needed.
3. Update the ComfyUI machine's worker and comfyui directories together. Install the checkpoints, encoders, VAEs and LoRAs listed in the supplied workflows. Use a ComfyUI build with the supplied nodes. Restart the existing Python worker with `worker\.venv\Scripts\python.exe worker\video_worker.py`. Update the worker requirements and AWS settings first.
4. Try a 1 MP text render and an edit from each installation. Check the image library on the originating installation. For a relay job, both installations download and verify the PNG from CloudFront. For a hub job, only the hub retrieves it.

## Image settings

- MOSS and Ideogram offer 1 and 2 MP. Ideogram also offers 4 MP and 4K (4096 px long edge). MP budgets use 1024 × 1024 pixels per MP. Alignment follows the exports, 16 px for MOSS and 32 px for Ideogram. Start small to check GPU memory, especially for multi-image edits.
- MiniMax H3 Image offers 1K, 2K (default) and 4K, with a 1024, 2048 or 4096 px long edge and 32 px alignment. The supplied workflows recommend about 4–20 MP. 1K and nonsquare 2K renders fall below that range. Use 4K for higher detail. Both workflows use the supplied Qwen prompt enhancer when enabled.
- H3 edits accept references named in the prompt as `<Picture 1>`, `<Picture 2>` and so on. The first picture sets the default aspect ratio.
- Edits take one to four images in selection order. Image 1 determines the default framing. Explicit ratios center-crop image 1. Very wide or tall source ratios are limited to 4:1 or 1:4. Additional references use the workflow's 1 MP scale.
- Input uploads fit 2048 × 2048 and the model's input budget (2 MP for MOSS, 4 MP for Ideogram and H3). Existing library originals are preserved.
- Prompt enhancement defaults on. MOSS edits reuse the MOSS text generator with an edit-specific instruction. Disabling enhancement sends the original prompt through the workflow, including any character identity instructions from the editor.
- These renders bypass OpenRouter generation and credit billing. Blank names use the beginning of the prompt. Existing library upload captioning still follows the app's usual settings.

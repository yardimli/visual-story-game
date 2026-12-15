<?php

namespace App\Services;

use App\Jobs\SyncVideo;
use App\Models\{Asset, ImageGeneration, VideoGeneration};
use Illuminate\Support\Facades\{DB, Storage, Validator};
use Illuminate\Validation\Rule;

class ComfyImages
{
    public static function model(string $id): ?array
    {
        return self::catalog()['models'][$id] ?? null;
    }

    private static function catalog(): array
    {
        return json_decode(file_get_contents(base_path('comfyui/images.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function settings(string $id, array $settings, int $count): array
    {
        $model = self::model($id);
        abort_unless($model && ($model['edit'] ? $count >= 1 && $count <= 4 : $count === 0),
            422, 'Select one to four images for edits and none for text to image.');
        $ratios = self::catalog()['ratios'];
        if ($model['edit']) $ratios[] = 'Source';
        return Validator::make($settings + [
            'resolution' => $model['defaultResolution'] ?? $model['resolutions'][0],
            'aspect_ratio' => $model['edit'] ? 'Source' : '1:1',
            'enhancer' => 'on',
        ], [
            'resolution' => ['required', Rule::in($model['resolutions'])],
            'aspect_ratio' => ['required', Rule::in($ratios)],
            'enhancer' => 'required|in:on,off',
        ])->validate();
    }

    public static function queue(ImageGeneration $image): void
    {
        $relay = config('video.mode') === 'relay';
        $id = $image->payload['model'];
        $model = self::model($id);
        $job = VideoGeneration::create([
            'image_generation_id' => $image->id,
            'name' => $image->name, 'prompt' => $image->payload['prompt'],
            'engine' => $id, 'engine_version' => $model['version'],
            'parameters' => self::settings($id, $image->payload, count($image->references)),
            'seed' => random_int(1, 9007199254740991),
            'status' => $relay ? 'forwarding' : 'queued', 'queued_at' => now(),
        ]);
        $paths = [];
        foreach ($image->references as $ref) {
            $paths[] = self::snapshot($job, $ref, $model['inputMP']);
        }
        $job->update(['reference_paths' => $paths]);
        if ($relay) SyncVideo::dispatch($job->id);
    }

    private static function snapshot(VideoGeneration $job, array $ref, int $limit): string
    {
        $disk = Storage::disk('local');
        $file = $disk->path($ref['path']);
        $size = @getimagesize($file);
        $ext = ['image/png'=>'png', 'image/jpeg'=>'jpg', 'image/webp'=>'webp'][$size['mime'] ?? ''] ?? null;
        abort_unless($ext, 422, 'Select a PNG, JPEG or WebP reference.');
        [$w, $h] = $size;
        $scale = min(1, 2048 / max($w, $h), sqrt($limit * 1024 * 1024 / ($w * $h)));
        $path = NamedIds::path('videos/'.$job->id, $job->name, $scale < 1 ? 'png' : $ext);
        if ($scale === 1) {
            abort_unless($disk->copy($ref['path'], $path), 422, 'Cannot copy reference.');
        } else {
            abort_unless(extension_loaded('gd') && $w * $h <= 64000000, 422, 'Resize the reference locally or enable PHP GD.');
            $source = @imagecreatefromstring(file_get_contents($file));
            abort_unless($source, 422, 'Cannot decode reference.');
            $target = imagescale($source, max(1, (int)($w*$scale)), max(1, (int)($h*$scale)), IMG_BICUBIC);
            imagesavealpha($target, true);
            ob_start();
            imagepng($target);
            abort_unless($disk->put($path, ob_get_clean()), 422, 'Cannot save resized reference.');
        }
        return $path;
    }

    public static function syncStatus(VideoGeneration $job): void
    {
        if (!$job->image_generation_id) return;
        $failed = in_array($job->status, ['draft','failed','cancelled']);
        if (!$failed && !$job->started_at && !$job->sync_error) return;
        ImageGeneration::whereKey($job->image_generation_id)->whereIn('status', ['queued','running'])
            ->update(['status' => $failed ? 'failed' : ($job->started_at ? 'running' : 'queued'),
                'started_at' => $job->started_at, 'error' => $job->error ?: $job->sync_error]);
    }

    public static function complete(VideoGeneration $video, string $source, bool $viaCloudFront = false): void
    {
        $info = @getimagesize($source);
        abort_unless(($info['mime'] ?? null) === 'image/png' && filesize($source) <= 64*1024*1024,
            422, 'Expected a PNG up to 64 MB.');
        DB::transaction(function () use ($video, $source, $viaCloudFront) {
            $job = VideoGeneration::whereKey($video->id)->lockForUpdate()->firstOrFail();
            if ($job->status === 'completed') return;
            abort_if(in_array($job->status, ['failed','cancelling','cancelled']), 409);
            $image = $job->image_generation_id
                ? ImageGeneration::whereKey($job->image_generation_id)->lockForUpdate()->firstOrFail() : null;
            $dir = $image ? app(ImageStorage::class)->prepare($image->story_id) : 'videos/'.$job->id;
            $path = NamedIds::path($dir, $job->name, 'png');
            abort_unless(Storage::disk('local')->put($path, file_get_contents($source)), 500, 'Cannot store image.');
            if ($image) {
                $asset = Asset::create([
                    'story_id'=>$image->story_id, 'custom_name'=>$image->payload['_asset_name'] ?? null,
                    'name'=>$image->name.' · render '.$image->id.'-1', 'path'=>$path,
                    'mime'=>'image/png', 'bytes'=>filesize($source),
                    'role'=>$image->category === 'characters' ? 'character' : ($image->kind === 'object' ? 'object' : 'scene'),
                ]);
                $image->update(['status'=>'completed', 'asset_ids'=>[$asset->id], 'error'=>null]);
            }
            $job->update(['status'=>'completed', 'progress'=>100, 'output_path'=>$path,
                'output_via_cloudfront' => $viaCloudFront, 'output_sha256'=>hash_file('sha256', $source), 'output_bytes'=>filesize($source),
                'completed_at'=>now(), 'error'=>null, 'sync_error'=>null]);
        });
    }
}

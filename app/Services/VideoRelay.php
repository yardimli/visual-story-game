<?php

namespace App\Services;

use App\Models\VideoGeneration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class VideoRelay
{
    public function sync(VideoGeneration $video): void
    {
        if (config('video.mode') !== 'relay') {
            return;
        }
        Cache::store('file')->lock('video-sync-'.$video->id, 600)->get(function () use ($video) {
            $job = $video->fresh();
            if (in_array($job->status, ['draft', 'completed', 'failed', 'cancelled'])) {
                return;
            }
            try {
                $url = rtrim(config('video.hub_url'), '/').'/api/video/relay';
                throw_unless(str_starts_with($url, 'https://') && config('video.relay_token'), new \RuntimeException('Configure an HTTPS VIDEO_HUB_URL and VIDEO_RELAY_TOKEN.'));
                $client = Http::withToken(config('video.relay_token'))->acceptJson()->connectTimeout(15)->timeout(60)->withoutRedirecting();
                if (! $job->remote_id) {
                    $streams = [];
                    try {
                        foreach (['first', 'last'] as $frame) {
                            if (! $job->{$frame.'_path'}) {
                                continue;
                            }
                            $streams[] = $stream = Storage::disk('local')->readStream($job->{$frame.'_path'});
                            throw_unless(is_resource($stream), new \RuntimeException('Queued frame file is missing.'));
                            $client->attach($frame, $stream, basename($job->{$frame.'_path'}));
                        }
                        foreach ($job->reference_paths ?? [] as $index => $path) {
                            $streams[] = $stream = Storage::disk('local')->readStream($path);
                            throw_unless(is_resource($stream), new \RuntimeException('Queued reference image is missing.'));
                            $client->attach('references['.$index.']', $stream, basename($path));
                        }
                        $response = $client->post($url, ['job_id' => $job->id, 'metadata' => json_encode($job->only(['name', 'prompt', 'engine', 'engine_version', 'parameters', 'seed']) + ['reference_count' => count($job->reference_paths ?? [])])])->throw()->json();
                        validator($response, ['id' => 'required|game_id'])->validate();
                        $job->update(['remote_id' => $response['id']]);
                    } finally {
                        foreach ($streams as $stream) {
                            if (is_resource($stream)) {
                                fclose($stream);
                            }
                        }
                    }
                }
                $client = Http::withToken(config('video.relay_token'))->acceptJson()->connectTimeout(15)->timeout(60)->withoutRedirecting();
                if ($job->fresh()->status === 'cancelling') {
                    $cancelled = $client->post($url.'/'.$job->remote_id.'/cancel')->throw()->json();
                    if ($cancelled['status'] === 'completed') {
                        VideoGeneration::whereKey($job->id)->where('status', 'cancelling')->update(['status' => 'downloading']);
                    }
                }
                $remote = $client->get($url.'/'.$job->remote_id)->throw()->json();
                validator($remote, ['status' => 'required|in:queued,claimed,submitting,running,uploading,completed,failed,cancelling,cancelled', 'progress' => 'required|integer|min:0|max:100'])->validate();
                $fields = array_intersect_key($remote, array_flip(['status', 'progress', 'started_at', 'heartbeat_at', 'error', 'completed_at']));
                if ($remote['status'] === 'completed') {
                    // Keep the local job pending until the verified output is stored locally.
                    if ($job->fresh()->status === 'cancelling') return;
                    VideoGeneration::whereKey($job->id)->where('status', '!=', 'cancelling')->update(['status' => 'downloading', 'sync_error' => null]);
                    if ($remote['output_via_cloudfront'] ?? false) {
                        app(CloudFrontOutputs::class)->download($job, $remote['output_sha256'] ?? '');
                        return;
                    }
                    // Older results have only a hub-local copy.
                    $temp = tempnam(sys_get_temp_dir(), 'video-');
                    try {
                        $client->withOptions(['sink' => $temp, 'progress' => function ($total, $downloaded) {
                            if (max($total, $downloaded) > config('video.max_upload_kb') * 1024) {
                                throw new \RuntimeException('Video exceeds the upload limit.');
                            }
                        }])->get($url.'/'.$job->remote_id.'/file')->throw();
                        throw_unless(hash_equals($remote['output_sha256'] ?? '', hash_file('sha256', $temp)), new \RuntimeException('Downloaded video checksum mismatch.'));
                        app(VideoFiles::class)->complete($job, $temp);
                    } finally {
                        @unlink($temp);
                    }
                } else {
                    $query = VideoGeneration::whereKey($job->id);
                    if (!in_array($remote['status'], ['cancelled', 'failed'])) $query->where('status', '!=', 'cancelling');
                    $query->update($fields + ['sync_error' => null]);
                }
            } catch (\Throwable $exception) {
                // A rejected import never started rendering. Stop polling and let
                // the creator fix/retry the same draft, rather than spin forever.
                $rejected = !$job->remote_id && $exception instanceof \Illuminate\Http\Client\RequestException
                    && in_array($exception->response->status(), [400, 401, 403, 404, 413, 415, 422, 426]);
                // Uncertain transport failures retain the same remote identity.
                $message = $exception instanceof \Illuminate\Http\Client\RequestException
                    ? ($exception->response->json('message') ?? 'Video hub request failed (HTTP '.$exception->response->status().').')
                    : $exception->getMessage();
                VideoGeneration::whereKey($job->id)->update(['sync_error' => mb_substr($message, 0, 2000)]);
                if ($rejected) VideoGeneration::whereKey($job->id)->where('status', 'cancelling')->update(['status' => 'cancelled']);
                VideoGeneration::whereKey($job->id)->whereNotIn('status', ['cancelling', 'cancelled'])->update(['sync_error' => mb_substr($message, 0, 2000)] + ($rejected
                    ? ['status'=>'draft', 'queued_at'=>null, 'progress'=>0] : []));
            } finally {
                if ($job->image_generation_id) ComfyImages::syncStatus($job->fresh());
            }
        });
    }
}

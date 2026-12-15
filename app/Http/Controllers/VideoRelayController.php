<?php

namespace App\Http\Controllers;

use App\Models\VideoGeneration;
use App\Services\VideoEngines;
use App\Services\ComfyImages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class VideoRelayController extends Controller
{
    public function catalog(VideoEngines $engines)
    {
        $images = ComfyImages::catalog();
        foreach ($images['models'] as &$model) {
            unset($model['workflow'], $model['outputNode']);
        }
        unset($model);
        $videos = [];
        foreach ($engines->all() as $id => $engine) {
            $videos[$id] = array_intersect_key($engine, array_flip(['label','version','supports_last_frame','max_references']));
            foreach ($engine['parameters'] as $key => $spec) {
                $videos[$id]['parameters'][$key] = array_intersect_key($spec,
                    array_flip(['label','type','default','min','max','step','options','description']));
            }
        }
        return response()->json($images + ['videos'=>$videos]);
    }

    public function store(Request $request, VideoEngines $engines)
    {
        $data = $request->validate([
            'job_id' => 'required|game_id', 'batch_id' => 'nullable|uuid', 'metadata' => 'required|json',
            'first' => 'sometimes|image|mimes:png,jpg,jpeg,webp|max:20480',
            'last' => 'nullable|image|mimes:png,jpg,jpeg,webp|max:20480',
            'references' => 'sometimes|array|max:9',
            'references.*' => 'required|image|mimes:png,jpg,jpeg,webp|max:20480',
        ]);
        $metadata = json_decode($data['metadata'], true);
        abort_unless(is_array($metadata), 422, 'Invalid job metadata.');
        $references = array_values($request->file('references', []));
        $id = $metadata['engine'] ?? null;
        if (is_string($id) && ($engine = ComfyImages::model($id))) {
            abort_if($request->hasFile('first'), 422);
            $fields = validator($metadata, [
                'name'=>'required|string|max:160', 'prompt'=>'required|string|max:20000',
                'engine'=>'required|string', 'parameters'=>'required|array',
            ])->validate();
            $fields['parameters'] = ComfyImages::settings($id, $fields['parameters'], count($references));
            $fields['engine_version'] = $engine['version'];
            $engine += ['max_references'=>4, 'supports_last_frame'=>false];
            foreach ($references as $file) {
                [$w,$h] = getimagesize($file->getRealPath());
                abort_if(max($w,$h)>2048 || $w*$h > $engine['inputMP']*1024*1024, 422, 'Oversized image reference.');
            }
        } else {
            $request->validate(['first'=>'required|file']);
            $fields = $engines->validate($metadata);
            $engine = $engines->all()[$fields['engine']];
        }
        abort_if(count($references) > ($engine['max_references'] ?? 0), 422, 'This engine does not support this many reference images.');
        abort_unless(($metadata['reference_count'] ?? 0) === count($references), 422, 'Reference image upload is incomplete.');
        abort_unless(($metadata['engine_version'] ?? null) === $engine['version'], 422, 'Update the engine catalog on both installations.');
        abort_if($request->hasFile('last') && ! $engine['supports_last_frame'], 422, 'This engine does not support a last frame.');
        $requestSeed = validator($metadata, ['seed' => 'required|integer|min:0|max:9007199254740991'])->validate();
        $token = $request->attributes->get('video_token');

        return DB::transaction(function () use ($request, $data, $fields, $requestSeed, $token, $references) {
            DB::table('video_access_tokens')->where('id', $token->id)->lockForUpdate()->first();
            $existing = VideoGeneration::where('origin_token_id', $token->id)->where('origin_job_id', $data['job_id'])->first();
            if ($existing) {
                return response()->json($existing->presentation());
            }
            $job = VideoGeneration::create($fields + $requestSeed + [
                'origin_batch_id' => $data['batch_id'] ?? null,
                'origin_token_id' => $token->id, 'origin_job_id' => $data['job_id'],
                'status' => 'queued', 'queued_at' => now(),
            ]);
            foreach (['first', 'last'] as $frame) {
                if ($file = $request->file($frame)) {
                    $job->{$frame.'_path'} = $file->storeAs('videos/'.$job->id, basename(\App\Services\NamedIds::path('videos/'.$job->id,$job->name,$file->extension())), 'local');
                    abort_unless($job->{$frame.'_path'}, 500, 'Could not store frame.');
                }
            }
            $paths = [];
            foreach ($references as $index => $file) {
                $path = $file->storeAs('videos/'.$job->id, basename(\App\Services\NamedIds::path('videos/'.$job->id,$job->name,$file->extension())), 'local');
                abort_unless($path, 500, 'Could not store reference image.');
                $paths[] = $path;
            }
            $job->reference_paths = $paths;
            $job->save();

            return response()->json($job->presentation(), 201);
        });
    }

    private function owner(Request $request, VideoGeneration $job): void
    {
        abort_unless($job->origin_token_id === $request->attributes->get('video_token')->id, 404);
    }

    public function show(Request $request, VideoGeneration $video)
    {
        $this->owner($request, $video);

        return response()->json($video->presentation() + [
            'queue_position' => $video->queuePosition(),
            'output_type' => ComfyImages::model($video->engine) ? 'image/png' : 'video/mp4',
        ]);
    }

    public function cancel(Request $request, VideoGeneration $video, \App\Services\VideoCancellation $cancellation)
    {
        $this->owner($request, $video);
        // Completion may win the race; let the origin synchronize that result.
        if (in_array($video->status, ['completed', 'failed'])) return response()->json($video->presentation());
        return response()->json($cancellation->cancel($video)->presentation());
    }

    public function file(Request $request, VideoGeneration $video)
    {
        $this->owner($request, $video);
        abort_unless($video->status === 'completed' && $video->output_path, 404);

        return response()->file(Storage::disk('local')->path($video->output_path), ['Content-Type' => ComfyImages::model($video->engine) ? 'image/png' : 'video/mp4']);
    }
}

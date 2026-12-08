<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\Story;
use App\Models\VideoGeneration;
use App\Services\VideoDrafts;
use App\Services\VideoEngines;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class VideoController extends Controller
{
    private function owner(Request $request, Story $story, ?VideoGeneration $video = null): void
    {
        abort_unless($story->user_id === $request->user()->id, 404);
        if ($video) {
            abort_unless($video->story_id === $story->id, 404);
        }
    }

    public function index(Request $request, Story $story)
    {
        $this->owner($request, $story);

        $categories = ImageCategoryController::jobCategories($story);
        $rank = array_flip($story->image_order ?? []);
        $images = \App\Models\ImageGeneration::where('story_id', $story->id)->latest('id')->get()
            ->sortBy(fn ($job) => $rank[$job->id] ?? -1);
        $assetOrder = [];
        $assetCategories = [];
        $compositions = [];
        foreach ($images as $image) {
            foreach ($image->asset_ids ?? [] as $id) {
                $assetOrder[$id] ??= count($assetOrder);
                $assetCategories[$id] ??= $categories[$image->id] ?? 'scene';
                $compositions[$id] ??= $image->payload['_composition'] ?? null;
            }
        }

        $used = $this->usedVideoIds($story);
        return response()->json([
            'image_categories' => ImageCategoryController::categories($story),
            'engines' => app(VideoEngines::class)->all(),
            'mode' => config('video.mode'),
            'assets' => Asset::withGenerationNames($story->assets()->whereNull('archived_at')->latest()->get(), $story->id)
                ->filter(fn ($asset) => str_starts_with($asset->mime, 'image/') && (! str_contains($asset->role ?? '', 'reference') || $asset->caption || $asset->caption_model))
                ->sortBy(fn ($asset) => $assetOrder[$asset->id] ?? PHP_INT_MAX)
                ->map(fn ($asset) => ['id' => $asset->id, 'name' => $asset->name, 'caption' => $asset->caption, 'url' => route('assets.show', $asset),
                    'composition' => $compositions[$asset->id] ?? null, 'category' => $asset->role === 'character' ? 'characters' : ($assetCategories[$asset->id] ?? 'scene')])->values(),
            'jobs' => VideoGeneration::where('story_id', $story->id)->latest()->get()->map(fn ($job) => $job->presentation() + ['in_use' => in_array($job->id, $used)]),
        ]);
    }

    public function store(Request $request, Story $story, VideoDrafts $drafts)
    {
        $this->owner($request, $story);

        return response()->json($drafts->save($story, $request->all())->presentation(), 201);
    }

    public function statuses(Request $request, Story $story)
    {
        $this->owner($request, $story);
        $data=$request->validate(['ids'=>'required|array|min:1|max:50','ids.*'=>'required|game_id|distinct']);
        $jobs=VideoGeneration::where('story_id',$story->id)->whereIn('id',$data['ids'])
            ->get(['id','story_id','status','progress','error','sync_error','queued_at','started_at','heartbeat_at','completed_at']);
        return response()->json([
            'jobs'=>$jobs->map(fn($job)=>array_intersect_key($job->presentation(),array_flip([
                'id','status','progress','error','sync_error','queued_at','started_at','heartbeat_at','completed_at','worker_offline','url',
            ])))->values(),
            'missing_ids'=>array_values(array_diff($data['ids'],$jobs->modelKeys())),
        ])->header('Cache-Control','private, no-store');
    }

    public function update(Request $request, Story $story, VideoGeneration $video, VideoDrafts $drafts)
    {
        $this->owner($request, $story, $video);

        return DB::transaction(function () use ($request, $story, $video, $drafts) {
            $job = VideoGeneration::whereKey($video->id)->lockForUpdate()->firstOrFail();
            abort_unless($job->status === 'draft', 409, 'Only pending drafts can be edited.');
            $job->update($drafts->validate($story, $request->all()));

            return response()->json($job->presentation());
        });
    }

    public function queue(Request $request, Story $story, VideoGeneration $video, VideoDrafts $drafts)
    {
        $this->owner($request, $story, $video);
        DB::transaction(function () use ($video, $drafts) {
            $drafts->queue(VideoGeneration::whereKey($video->id)->lockForUpdate()->firstOrFail());
        });

        return response()->json($video->fresh()->presentation(), 202);
    }

    private function usedVideoIds(Story $story): array
    {
        $ids = [];
        foreach ($story->pages()->get() as $page) {
            foreach ($page->visual_document['visuals'] ?? [] as $visual) {
                if (!empty($visual['background_video_id'])) $ids[] = $visual['background_video_id'];
                if (!empty($visual['intro_video_id'])) $ids[] = $visual['intro_video_id'];
                foreach ($visual['hotspots'] ?? [] as $area) {
                    if (!empty($area['action_video_id'])) $ids[] = $area['action_video_id'];
                }
            }
        }
        return array_unique($ids);
    }

    public function archive(Request $request, Story $story, VideoGeneration $video)
    {
        $this->owner($request, $story, $video);
        $data = $request->validate(['archived' => 'required|boolean']);
        return DB::transaction(function () use ($story, $video, $data) {
            $job = VideoGeneration::whereKey($video->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($job->status, ['draft', 'completed', 'failed', 'cancelled']), 409, 'Wait for this job to finish before archiving it.');
            abort_if($data['archived'] && in_array($job->id, $this->usedVideoIds($story)), 409, 'Remove this video from its scenes before archiving it.');
            $job->update(['archived_at' => $data['archived'] ? now() : null]);
            return response()->json($job->presentation());
        });
    }

    public function cancel(Request $request, Story $story, VideoGeneration $video, \App\Services\VideoCancellation $cancellation)
    {
        $this->owner($request, $story, $video);
        $job = $cancellation->cancel($video, config('video.mode') === 'relay');
        if (config('video.mode') === 'relay') \App\Jobs\SyncVideo::dispatch($job->id);
        return response()->json($job->presentation());
    }

    public function destroy(Request $request, Story $story, VideoGeneration $video)
    {
        $this->owner($request, $story, $video);
        DB::transaction(function () use ($video) {
            $job = VideoGeneration::whereKey($video->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($job->status, ['draft', 'completed', 'failed', 'cancelled']), 409, 'Wait for this job to finish before deleting it.');
            foreach (\App\Models\StoryPage::where('story_id', $job->story_id)->lockForUpdate()->get() as $page) {
                $document = $page->visual_document;
                $changed = false;
                foreach ($document['visuals'] ?? [] as $index => $visual) {
                    foreach ($visual['hotspots'] ?? [] as $areaIndex => $area) {
                        if (($area['action_video_id'] ?? null) === $job->id) {
                            $document['visuals'][$index]['hotspots'][$areaIndex]['action_video_id'] = null;
                            $changed = true;
                        }
                    }
                    if (($visual['background_video_id'] ?? null) === $job->id) {
                        $document['visuals'][$index]['background_video_id'] = null;
                        $document['visuals'][$index]['background_video_enabled'] = false;
                        $changed = true;
                    }
                    if (($visual['intro_video_id'] ?? null) === $job->id) {
                        $document['visuals'][$index]['intro_video_id'] = null;
                        $changed = true;
                    }
                }
                if ($changed) $page->update(['visual_document' => $document, 'visual_revision' => $page->visual_revision + 1]);
            }
            $job->delete();
            Storage::disk('local')->deleteDirectory('videos/'.$job->id);
        });

        return response()->noContent();
    }

    public function frame(Request $request, Story $story, VideoGeneration $video, string $frame)
    {
        $this->owner($request, $story, $video);
        abort_unless(in_array($frame, ['first', 'last']), 404);
        $path = $frame === 'first' ? $video->first_path : $video->last_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);
        if ($request->boolean('thumbnail')) return app(\App\Services\ImageThumbnails::class)->response($path);
        return response()->file(Storage::disk('local')->path($path), [
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function file(Request $request, Story $story, VideoGeneration $video)
    {
        $this->owner($request, $story, $video);
        abort_unless($video->status === 'completed' && $video->output_path, 404);

        return response()->file(Storage::disk('local')->path($video->output_path), [
            'Content-Type' => 'video/mp4', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}

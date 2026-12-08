<?php
namespace App\Services;

use App\Models\{Asset, ImageGeneration, Story, StoryPage};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class UploadedImageLibrary
{
    // Uploads share library records with renders, but never submit an AI generation job.
    public function register(Story $story, Asset $asset, ?StoryPage $page = null): ?ImageGeneration
    {
        $page ??= $story->pages()->orderBy('position')->first();
        if (!$page) return null;
        return DB::transaction(function () use ($story, $asset, $page) {
            Story::whereKey($story->id)->lockForUpdate()->firstOrFail();
            foreach (ImageGeneration::where('story_id', $story->id)->get() as $job) {
                if (in_array($asset->id, $job->asset_ids ?? [], true)) return $job;
            }
            return ImageGeneration::create([
                'story_id'=>$story->id, 'user_id'=>$story->user_id, 'story_page_id'=>$page->id,
                'visual_id'=>\App\Services\NamedIds::next($asset->name,$story), 'request_key'=>(string) Str::uuid(),
                'name'=>mb_substr($asset->custom_name ?? $asset->name, 0, 160),
                'kind'=>$asset->role === 'object' ? 'object' : 'scene',
                'category'=>$asset->role === 'character' ? 'characters' : ($asset->role === 'object' ? 'inventory' : 'scene'),
                'status'=>'completed', 'asset_ids'=>[$asset->id],
                'payload'=>['_uploaded'=>true, 'prompt'=>$asset->caption ?? '', 'model'=>''],
                'references'=>[['id'=>$asset->id]], 'pricing'=>[],
                'created_at'=>$asset->created_at,
            ]);
        });
    }

    public function sync(Story $story, StoryPage $page): void
    {
        $linked = ImageGeneration::where('story_id', $story->id)->get(['asset_ids'])->flatMap(fn ($job) => $job->asset_ids ?? [])->all();
        foreach ($story->assets()->where(fn ($query) => $query->whereNotNull('caption')->orWhereNotNull('caption_model'))->whereNotIn('id', $linked)->get() as $asset) {
            $this->register($story, $asset, $page);
        }
    }

    public function present(ImageGeneration $job): array
    {
        return [
            'id'=>$job->id, 'page_id'=>$job->story_page_id, 'visual_id'=>$job->visual_id,
            'name'=>$job->name, 'category'=>$job->category, 'status'=>$job->status,
            'asset_ids'=>$job->asset_ids, 'uploaded'=>true, 'prompt'=>$job->payload['prompt'],
            'model'=>'', 'references'=>array_column($job->references, 'id'), 'settings'=>[],
            'created_at'=>$job->created_at, 'composition'=>null, 'video_prompt'=>'',
        ];
    }
}

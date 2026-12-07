<?php

namespace App\Services;

use App\Models\{Story, StoryCharacter, ImageGeneration};

class CharacterLibrary
{
    public function present(Story $story): array
    {
        $characters = StoryCharacter::where('story_id', $story->id)->orderBy('name')->get();
        $definitions=app(CharacterSets::class);
        $allViews=$characters->flatMap(function($c)use($definitions){
            $views=$c->views??[];if($c->original)$views[]=$c->original;
            foreach($definitions->definitions($c) as $set)$views=array_merge($views,$set['views']);
            return $views;
        });
        $jobs=ImageGeneration::where('story_id',$story->id)->whereIn('id',$allViews->pluck('image_id')->filter()->unique())->get()->keyBy('id');
        $assets=$story->assets()->whereNull('archived_at')->get()->keyBy('id');
        $resolve=function($view)use($story,$jobs,$assets){
            $job=$jobs->get($view['image_id']??null);
            $asset=$assets->get($job?($job->asset_ids[0]??null):($view['asset_id']??null));
            return array_merge($view,[
                'asset_id'=>$asset?->id,'image_id'=>$view['image_id']??null,'url'=>$asset?route('assets.show',$asset):null,
                'status'=>$asset?'ready':($job?->status??'not_rendered'),'error'=>$job?->error,
                'rendered_ratio'=>$job?->payload['aspect_ratio']??null,
                'image_url'=>$job?route('images.studio',[$story,$job->story_page_id,'image'=>$job->id,'open'=>1]):null,
            ]);
        };
        return $characters->map(function($character)use($definitions,$resolve){
            $data=$character->only(['id','name','full_name','speech_model','speech_voice','description','revision']);
            $data['original']=$resolve($character->original??(($character->views??[])[0]??[]));
            $data['sets']=array_map(function($set)use($resolve){$set['views']=array_map($resolve,$set['views']);return $set;},$definitions->definitions($character));
            if($character->sets===null)$data['views']=array_map($resolve,$character->views??[]);
            else {
                $data['views']=[];
                if($data['original']['asset_id'])$data['views'][]=['label'=>'Original']+$data['original'];
                foreach($data['sets'] as $set)foreach($set['views'] as $view)if($view['asset_id']||$view['image_id'])$data['views'][]=array_merge($view,['label'=>$set['name'].' · '.$view['label'],'set_id'=>$set['id'],'set_name'=>$set['name'],'modifier'=>$set['modifier']]);
            }
            $data['thumbnail']=$data['original']['url']??collect($data['views'])->first(fn($v)=>!empty($v['url']))['url']??null;
            return $data;
        })->all();
    }

    public function referenceInstructions(Story $story, array $referenceIds): string
    {
        $lines = [];
        foreach ($this->present($story) as $character) {
            $views = [];
            foreach ($character['views'] as $view) {
                $index = array_search($view['asset_id'], $referenceIds, true);
                if ($view['asset_id'] && $index !== false) $views[] = 'reference image '.($index + 1).' ('.$view['label'].')'.(!empty($view['modifier'])?' Appearance set: '.$view['modifier']:'');
            }
            if ($views) $lines[] = $character['name'].': '.implode(', ', $views).'. Appearance: '.($character['description'] ?? 'Match the reference views.');
        }
        return $lines ? "\n\nCharacter identity references:\n".implode("\n", $lines)."\nThese views depict the same character for each named profile, not additional people. Preserve each character's facial features, proportions, distinguishing marks and appearance across views. Follow the scene prompt for pose, action and intentional outfit changes; do not substitute a different character." : '';
    }
}

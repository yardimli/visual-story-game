<?php
namespace App\Services;

use App\Models\Story;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DialogAuthoring
{
    public function frames(Story $story, mixed $frames): array
    {
        $data=validator(['frames'=>$frames],[
            'frames'=>'required|array|min:1|max:200',
            'frames.*'=>'array:id,character_id,asset_id,text,sound_id',
            'frames.*.character_id'=>['required','uuid',Rule::exists('story_characters','id')->where('story_id',$story->id)],
            'frames.*.asset_id'=>['nullable','integer',Rule::exists('assets','id')->where('story_id',$story->id)->where(fn($q)=>$q->where('mime','like','image/%'))],
            'frames.*.text'=>'required|string|max:5000',
            'frames.*.sound_id'=>['nullable','integer',Rule::exists('story_sounds','id')->where('story_id',$story->id)],
        ])->validate();
        $characters=collect(app(CharacterLibrary::class)->present($story))->keyBy('id');
        return array_map(function($frame)use($characters){
            $character=$characters[$frame['character_id']];
            return ['id'=>(string)Str::uuid(),'character_id'=>$frame['character_id'],
                'asset_id'=>$frame['asset_id']??$character['original']['asset_id']??collect($character['views'])->firstWhere('status','ready')['asset_id']??null,
                'text'=>$frame['text'],'sound_id'=>$frame['sound_id']??null];
        },$data['frames']);
    }

    public function preview(Story $story, array $frames): array
    {
        $names=\App\Models\StoryCharacter::where('story_id',$story->id)->pluck('name','id');
        return array_map(fn($frame)=>['speaker'=>$names[$frame['character_id']]??'Character','text'=>$frame['text'],'image'=>$frame['asset_id'],'audio'=>$frame['sound_id']??'Match text automatically'],$frames);
    }
}

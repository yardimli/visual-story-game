<?php

namespace App\Http\Controllers;

use App\Models\{Story, StoryCharacter, ImageGeneration};
use App\Services\{CharacterLibrary, ImageDrafts};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CharacterController extends Controller
{
    private function owner(Request $request, Story $story, ?StoryCharacter $character = null): void
    {
        abort_unless($story->user_id === $request->user()->id && (!$character || $character->story_id === $story->id), 404);
    }
    public function index(Request $request, Story $story, CharacterLibrary $library)
    {
        $this->owner($request, $story);
        return response()->json(['presets'=>app(\App\Services\CharacterSets::class)->presets(),'default_prompt'=>\App\Services\CharacterSets::MAIN,'default_modifier'=>\App\Services\CharacterSets::MODIFIER,'characters' => $library->present($story), 'assets' => $story->assets()->whereNull('archived_at')->where('role', '!=', 'extraction_reference')->latest()->get()->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'url' => route('assets.show', $a)])]);
    }
    public function save(Request $request, Story $story, ?StoryCharacter $character = null)
    {
        $this->owner($request, $story, $character);
        $saved = $request->has('sets') ? app(\App\Services\CharacterSets::class)->save($story,$request->all(),$character) : app(\App\Services\CharacterProfiles::class)->save($story, $request->all(), $character);
        return response()->json(['id' => $saved->id, 'revision' => $saved->revision], $character ? 200 : 201);
    }
    public function destroy(Request $request, Story $story, StoryCharacter $character)
    {
        $this->owner($request, $story, $character);
        $data = $request->validate(['revision' => 'required|integer']);
        abort_unless(StoryCharacter::whereKey($character->id)->where('revision', $data['revision'])->delete(), 409, 'This character changed elsewhere. Reload before deleting.');
        return response()->json(['deleted' => $character->id]);
    }
    public function render(Request $request, Story $story, StoryCharacter $character)
    {
        $this->owner($request,$story,$character);
        $data=$request->validate(['revision'=>'required|integer','page_id'=>['required','integer',Rule::exists('story_pages','id')->where('story_id',$story->id)],'set_id'=>'nullable|string|max:80','view_key'=>'required|string|max:80','model'=>'required|string|max:200','settings'=>'present|array','request_key'=>'required|game_id']);
        return DB::transaction(function()use($request,$story,$character,$data){
            $record=StoryCharacter::whereKey($character->id)->lockForUpdate()->firstOrFail();
            abort_if($record->revision!==$data['revision'],409,'This character changed. Reload before rendering.');
            $library=app(CharacterLibrary::class);$definition=app(\App\Services\CharacterSets::class);
            $resolved=collect($library->present($story))->firstWhere('id',$record->id);
            $sets=$definition->definitions($record);$setIndex=null;$viewIndex=null;$set=null;$view=null;
            if($data['view_key']!=='original'){
                $setIndex=collect($sets)->search(fn($s)=>$s['id']===($data['set_id']??null));abort_if($setIndex===false,404);
                $set=$sets[$setIndex];$viewIndex=collect($set['views'])->search(fn($v)=>$v['key']===$data['view_key']);abort_if($viewIndex===false,404);$view=$set['views'][$viewIndex];
                abort_unless($resolved['original']['asset_id'],422,'Render or choose the original character image before rendering other views.');
            }
            $slot=$view??($record->original??[]);
            $existing=isset($slot['image_id'])?ImageGeneration::where('story_id',$story->id)->find($slot['image_id']):null;
            abort_if($existing && in_array($existing->status,['queued','running']),409,'This reference is already rendering.');
            $page=$story->pages()->findOrFail($data['page_id']);
            $router=app(\App\Services\OpenRouter::class);
            if($existing && $existing->status==='failed'){
                $retry=Request::create($request->url(),'POST',['request_key'=>$data['request_key']]);$retry->setUserResolver(fn()=>$request->user());
                return app(SceneController::class)->retry($retry,$story,$page,$existing,$router);
            }
            $refs=[];
            if($view){
                $refs[]=$resolved['original']['asset_id'];
                $resolvedSet=collect($resolved['sets'])->firstWhere('id',$set['id']);
                $front=collect($resolvedSet['views'])->firstWhere('key','front');
                if($view['key']!=='front' && !empty($front['asset_id']))$refs[]=$front['asset_id'];
            }
            $refs=array_values(array_unique($refs));
            $name=mb_substr($record->name.' · '.($set?$set['name'].' · '.$view['label']:'Original'),0,160);
            $image=app(ImageDrafts::class)->save($story,$page,['name'=>$name,'model'=>$data['model'],'prompt'=>$definition->prompt($story,$record,$set,$view),'references'=>$refs,'settings'=>$data['settings']],$existing?->status==='draft'?$existing:null);
            $image->update(['category'=>'characters']);
            $input=Request::create($request->url(),'POST',['revision'=>$page->visual_revision,'draft_id'=>$image->id,'name'=>$name,'model'=>$data['model'],'request_key'=>$data['request_key'],'references'=>$refs,'settings'=>$data['settings']]);$input->setUserResolver(fn()=>$request->user());
            $response=app(SceneController::class)->generate($input,$story,$page,$router);
            if($view){$sets[$setIndex]['views'][$viewIndex]['image_id']=$image->id;unset($sets[$setIndex]['views'][$viewIndex]['asset_id']);$record->sets=$sets;}
            else $record->original=array_merge($record->original??[],['image_id'=>$image->id]);
            $record->revision++;$record->save();
            return $response;
        });
    }

    public function draft(Request $request, Story $story, StoryCharacter $character, ImageDrafts $drafts)
    {
        $this->owner($request, $story, $character);
        $data = $request->validate(['revision' => 'required|integer', 'page_id' => ['required', 'integer', Rule::exists('story_pages', 'id')->where('story_id', $story->id)], 'label' => 'required|string|max:160','set_id'=>'sometimes|nullable|string|max:80','view_key'=>'sometimes|nullable|string|max:80','prompt'=>'sometimes|nullable|string|max:2000']);
        return DB::transaction(function () use ($story, $character, $drafts, $data) {
            $record = StoryCharacter::whereKey($character->id)->lockForUpdate()->firstOrFail();
            abort_if($record->revision !== $data['revision'], 409, 'This character changed elsewhere. Reload before preparing a view.');
            $views = $record->views ?? [];
            $sets=$record->sets;$setIndex=null;$viewIndex=null;
            if($sets!==null){
                $setIndex=isset($data['set_id'])?collect($sets)->search(fn($set)=>$set['id']===$data['set_id']):0;
                abort_if($setIndex===false || !isset($sets[$setIndex]),422,'Choose an existing appearance set.');
                $viewIndex=collect($sets[$setIndex]['views'])->search(fn($view)=>isset($data['view_key'])?$view['key']===$data['view_key']:strcasecmp($view['label'],$data['label'])===0);
                abort_if(isset($data['view_key']) && $viewIndex===false,422,'Choose an existing character view.');
                abort_if($viewIndex===false && count($sets[$setIndex]['views'])>=96,422,'This set already has 96 views.');
            }else abort_if(count($views)>=16,422,'A character can have up to 16 views.');
            $resolved = collect(app(CharacterLibrary::class)->present($story))->firstWhere('id', $record->id);
            $references = array_values(array_unique(array_filter(array_column($resolved['views'], 'asset_id'))));
            if($sets!==null)$references=array_values(array_filter([$resolved['original']['asset_id']??null]));
            $page = $story->pages()->findOrFail($data['page_id']);
            $image = $drafts->save($story, $page, ['name' => mb_substr($record->name.' · '.$data['label'], 0, 160), 'model' => $story->image_model ?? '', 'prompt' => 'Create a character reference view of '.$record->name.'. View: '.($data['prompt']??$data['label']).($sets!==null?'. Appearance set: '.$sets[$setIndex]['modifier']:'').'. Appearance: '.$record->description.'. Use a simple neutral background and preserve the identity in the supplied reference views. Show only this character with clearly readable features. Story visual direction: '.$story->style, 'references' => $references]);
            $image->update(['category' => 'characters']);
            if($sets!==null){
                if($viewIndex===false){$sets[$setIndex]['views'][]=['key'=>\App\Services\NamedIds::next($data['label'],$story),'label'=>$data['label'],'group'=>'Additional','prompt'=>$data['prompt']??$data['label']];$viewIndex=count($sets[$setIndex]['views'])-1;}
                $sets[$setIndex]['views'][$viewIndex]['image_id']=$image->id;
                unset($sets[$setIndex]['views'][$viewIndex]['asset_id']);
                if(isset($data['prompt']))$sets[$setIndex]['views'][$viewIndex]['prompt']=$data['prompt'];
                $record->update(['sets'=>$sets,'revision'=>$record->revision+1]);
            }else{
                $views[] = ['label' => $data['label'], 'image_id' => $image->id];
                $record->update(['views' => $views, 'revision' => $record->revision + 1]);
            }
            return response()->json(['url' => route('images.studio', [$story, $page, 'image' => $image->id, 'open' => 1])], 201);
        });
    }
}

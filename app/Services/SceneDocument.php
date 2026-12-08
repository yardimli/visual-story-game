<?php
namespace App\Services;
use App\Models\Story;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
class SceneDocument {
 public function validate(Story $story, array $document, ?int $pageId=null): array {
  $document=AreaActionSettings::document($document);
  $stateRules=[];
  foreach(['visuals.*','visuals.*.hotspots.*'] as $path){
   foreach(['sound_id','action_sound_id'] as $field)$stateRules[$path.'.'.$field]=['sometimes','nullable',function($a,$v,$fail)use($story){if($v!=='silent' && (!is_numeric($v)||!\App\Models\StorySound::where('story_id',$story->id)->whereKey($v)->exists()))$fail('Choose a sound in this story, default, or silent.');}];
   $stateRules[$path.'.sound_volume']='sometimes|numeric|min:0|max:1';
  }
  $stateRules['visuals.*.intro_video_repeat']='sometimes|boolean';
  $stateRules['visuals.*.hotspots.*.action_video_id']=['sometimes','nullable','game_id',\Illuminate\Validation\Rule::exists('video_generations','id')->where('story_id',$story->id)->where('status','completed')];
  $stateRules['visuals.*.hotspots.*.action_video_pause_music']='sometimes|boolean';
  $stateRules['visuals.*.intro_video_muted']='sometimes|boolean';
  $stateRules['visuals.*.intro_video_pause_music']='sometimes|boolean';
  $stateRules['visuals.*.intro_video_id']=['sometimes','nullable','game_id',\Illuminate\Validation\Rule::exists('video_generations','id')->where('story_id',$story->id)->where('status','completed')];
  $stateRules['visuals.*.background_video_id']=$stateRules['visuals.*.intro_video_id'];
  $stateRules['visuals.*.background_video_enabled']='sometimes|boolean';
  $stateRules['visuals.*.background_video_muted']='sometimes|boolean';
  $stateRules['visuals.*.dialog_delay_ms']='sometimes|integer|min:0|max:60000';
  $stateRules['visuals.*.background_video_start']='sometimes|numeric|min:0|max:86400';
  $stateRules['visuals.*.background_video_end']='sometimes|nullable|numeric|gt:visuals.*.background_video_start|max:86400';
  $stateRules['visuals.*.background_video_loops']='sometimes|integer|min:1|max:99';
  $stateRules['visuals.*.music_mode']='sometimes|in:keep,replace,stop';
  $stateRules['visuals.*.music_id']=['sometimes','nullable','integer',\Illuminate\Validation\Rule::exists('story_sounds','id')->where('story_id',$story->id)];
  $stateRules['visuals.*.music_loop']='sometimes|boolean';$stateRules['visuals.*.sound_loop']='sometimes|boolean';
  foreach(['visuals.*.skip_rules.*.flag_conditions','visuals.*.hotspots.*.auto_state.flag_conditions','visuals.*.hotspots.*.visible_when','visuals.*.hotspots.*.disabled_when','visuals.*.hotspots.*.flag_conditions','visuals.*.hotspots.*.flag_effects','visuals.*.hotspots.*.inventory_rules.*.flag_conditions','visuals.*.hotspots.*.inventory_rules.*.flag_effects','visuals.*.hotspots.*.choices.*.flag_effects'] as $path){$stateRules[$path]='sometimes|array|max:100';$stateRules[$path.'.*']='array:key,value';$stateRules[$path.'.*.key']=['required',\Illuminate\Validation\Rule::in(array_column($story->game_flags??[],'key'))];$stateRules[$path.'.*.value']='required|boolean';}
  foreach(['default_bounds','default_overlay_bounds','container_bounds','image_bounds'] as $field){
   $path='visuals.*.hotspots.*.'.$field;$stateRules[$path]='sometimes|array:x,y,width,height';
   foreach(['x','y','width','height'] as $axis)$stateRules[$path.'.'.$axis]='required_with:'.$path.'|numeric|min:'.(in_array($axis,['width','height'])?'0.005':'0').'|max:1';
  }
  $v=Validator::make($document,$stateRules+[
   'visuals'=>'present|array|max:100', 'visuals.*'=>'array:dialog_delay_ms,background_video_start,background_video_end,background_video_id,background_video_enabled,background_video_muted,background_video_loops,auto_advance,scene_type,dialog_frames,dialog_layout,id,name,kind,intro_video_id,intro_video_repeat,intro_video_pause_music,intro_video_muted,music_mode,music_id,music_loop,action_sound_id,sound_id,sound_volume,sound_loop,asset_id,prompt,video_prompt,hotspots,actions,description,description_position,description_width,skip_rules,dialog_background,dialog_border,dialog_footer',
   'visuals.*.id'=>'required|game_id|distinct','visuals.*.name'=>'required|string|max:160','visuals.*.kind'=>'required|in:scene,object',
   'visuals.*.auto_advance'=>'sometimes|array:enabled,delay_seconds,target_page_id,target_scene_id',
   'visuals.*.auto_advance.enabled'=>'required_with:visuals.*.auto_advance|boolean',
   'visuals.*.auto_advance.delay_seconds'=>'sometimes|numeric|min:0|max:3600',
   'visuals.*.auto_advance.target_page_id'=>'nullable|integer',
   'visuals.*.auto_advance.target_scene_id'=>'nullable|game_id',
   'visuals.*.scene_type'=>'sometimes|in:normal,dialog',
   'visuals.*.dialog_layout'=>'sometimes|array:name_format,name_position,portrait_position,characters',
   'visuals.*.dialog_layout.name_format'=>'sometimes|in:name,full_name',
   'visuals.*.dialog_layout.name_position'=>'sometimes|in:inside,label',
   'visuals.*.dialog_layout.portrait_position'=>'sometimes|in:left,right,none,characters',
   'visuals.*.dialog_layout.characters'=>'sometimes|array|max:200',
   'visuals.*.dialog_layout.characters.*'=>'array:character_id,position',
   'visuals.*.dialog_layout.characters.*.character_id'=>['required','game_id',\Illuminate\Validation\Rule::exists('story_characters','id')->where('story_id',$story->id)],
   'visuals.*.dialog_layout.characters.*.position'=>'required|in:left,right,none',
   'visuals.*.dialog_frames'=>'sometimes|array|max:200',
   'visuals.*.dialog_frames.*'=>'array:id,character_id,asset_id,text,sound_id,scene_people',
   'visuals.*.hotspots.*.character_id'=>['sometimes','nullable','game_id',\Illuminate\Validation\Rule::exists('story_characters','id')->where('story_id',$story->id)],
   'visuals.*.dialog_frames.*.scene_people'=>'sometimes|array|max:100',
   'visuals.*.dialog_frames.*.scene_people.*'=>'array:area_id,asset_id,x,y,width,height',
   'visuals.*.dialog_frames.*.scene_people.*.area_id'=>'required|game_id',
   'visuals.*.dialog_frames.*.scene_people.*.asset_id'=>['nullable','integer',\Illuminate\Validation\Rule::exists('assets','id')->where('story_id',$story->id)->where(fn($query)=>$query->where('mime','like','image/%'))],
   'visuals.*.dialog_frames.*.scene_people.*.x'=>'required|numeric|min:0|max:1',
   'visuals.*.dialog_frames.*.scene_people.*.y'=>'required|numeric|min:0|max:1',
   'visuals.*.dialog_frames.*.scene_people.*.width'=>'required|numeric|min:0.005|max:1',
   'visuals.*.dialog_frames.*.scene_people.*.height'=>'required|numeric|min:0.005|max:1',
   'visuals.*.dialog_frames.*.id'=>'required|game_id',
   'visuals.*.dialog_frames.*.character_id'=>['nullable','game_id',\Illuminate\Validation\Rule::exists('story_characters','id')->where('story_id',$story->id)],
   'visuals.*.dialog_frames.*.asset_id'=>['nullable','integer',\Illuminate\Validation\Rule::exists('assets','id')->where('story_id',$story->id)->where(fn($query)=>$query->where(fn($query)=>$query->where('mime','like','image/%')))],
   'visuals.*.dialog_frames.*.text'=>'nullable|string|max:5000',
   'visuals.*.dialog_frames.*.sound_id'=>['nullable','integer',\Illuminate\Validation\Rule::exists('story_sounds','id')->where('story_id',$story->id)],
   'visuals.*.description'=>'sometimes|nullable|string|max:3000','visuals.*.asset_id'=>'nullable|integer','visuals.*.video_prompt'=>'sometimes|nullable|string|max:5000','visuals.*.prompt'=>'nullable|string|max:10000','visuals.*.hotspots'=>'present|array|max:100',
   'visuals.*.dialog_background'=>['sometimes','regex:/^#[0-9a-fA-F]{6}$/'],
   'visuals.*.dialog_border'=>['sometimes','regex:/^#[0-9a-fA-F]{6}$/'],
   'visuals.*.dialog_footer'=>['sometimes','regex:/^#[0-9a-fA-F]{6}$/'],
   'visuals.*.hotspots.*.auto_state'=>'sometimes|array:enabled,sticky,flag_conditions,placements,original_target,changed_target',
   'visuals.*.hotspots.*.auto_state.enabled'=>'sometimes|boolean',
   'visuals.*.hotspots.*.auto_state.sticky'=>'sometimes|boolean',
   'visuals.*.hotspots.*.auto_state.placements'=>'sometimes|array|max:100',
   'visuals.*.hotspots.*.auto_state.placements.*'=>'array:area_id,object_id',
   'visuals.*.hotspots.*.auto_state.placements.*.area_id'=>'required|game_id',
   'visuals.*.hotspots.*.auto_state.placements.*.object_id'=>'required|game_id',
   'visuals.*.hotspots.*.auto_state.original_target'=>'nullable|game_id',
   'visuals.*.hotspots.*.auto_state.changed_target'=>'nullable|game_id',
   'visuals.*.hotspots.*.changed_unavailable_text'=>'sometimes|nullable|string|max:3000',
   'visuals.*.hotspots.*.click_behavior'=>'sometimes|in:text,direct',
   'visuals.*.hotspots.*.action_preset'=>'sometimes|in:take,open,close,look,enter,search,read,talk,continue,back,press,open_close,pull_push,turn_on_off,insert_remove,custom_single,custom_dual',
   'visuals.*.hotspots.*.action_label'=>'sometimes|nullable|string|max:160',
   'visuals.*.hotspots.*.changed_action_label'=>'sometimes|nullable|string|max:160',
   'visuals.*.hotspots.*.restart_game'=>'sometimes|boolean',
   'visuals.*.hotspots.*.move_after_examine'=>'sometimes|boolean',
   'visuals.*.hotspots.*.animate_hover_text'=>'sometimes|boolean',
   'visuals.*.hotspots.*.overlay_always'=>'sometimes|boolean',
   'visuals.*.hotspots.*.show_hover_text'=>'sometimes|boolean',
   'visuals.*.skip_rules'=>'sometimes|array|max:50',
   'visuals.*.skip_rules.*'=>'array:id,object_ids,flag_conditions,target_page_id,target_scene_id',
   'visuals.*.skip_rules.*.id'=>'required|game_id',
   'visuals.*.skip_rules.*.object_ids'=>'present|array|max:100',
   'visuals.*.skip_rules.*.object_ids.*'=>'required|game_id',
   'visuals.*.skip_rules.*.target_page_id'=>'nullable|integer',
   'visuals.*.skip_rules.*.target_scene_id'=>'nullable|game_id',
   'visuals.*.actions.*.flag_effects'=>'sometimes|array|max:100',
   'visuals.*.actions.*.flag_effects.*'=>'array:key,value',
   'visuals.*.actions.*.flag_effects.*.key'=>['required',\Illuminate\Validation\Rule::in(array_column($story->game_flags??[],'key'))],
   'visuals.*.actions.*.flag_effects.*.value'=>'required|boolean',
   'visuals.*.actions'=>'sometimes|array|max:50','visuals.*.actions.*'=>'array:id,label,target_id,flag_effects','visuals.*.actions.*.id'=>'required|game_id','visuals.*.actions.*.label'=>'required|string|max:160','visuals.*.actions.*.target_id'=>'nullable|game_id',
   'visuals.*.hotspots.*.is_container'=>'sometimes|boolean','visuals.*.hotspots.*.container_parent_id'=>'sometimes|game_id','visuals.*.hotspots.*.container_plan_id'=>'sometimes|integer',
   'visuals.*.hotspots.*'=>'array:character_id,action_video_id,action_video_pause_music,changed_unavailable_text,click_behavior,action_preset,action_label,changed_action_label,restart_game,auto_state,visible_when,disabled_when,move_after_examine,is_container,container_parent_id,container_plan_id,container_bounds,id,label,action_sound_id,sound_id,sound_volume,description,x,y,width,height,cursor,action_cursor,initial_empty,placement_enabled,collectible_flag,action,target_id,object_id,state_prompt,state_description,state_description_immediate,state_asset_id,state_flag,overlay,image_size,image_bounds,overlay_bounds,default_bounds,default_overlay_bounds,overlay_asset_id,overlay_alignment,overlay_always,animate_hover_text,show_hover_text,interaction_text,fallback_text,inventory_rules,choices,description_position,target_page_id,target_scene_id,availability_enabled,flag_conditions,required_items,unavailable_text,flag_effects',
   'visuals.*.hotspots.*.initial_empty'=>'sometimes|boolean',
   'visuals.*.hotspots.*.placement_enabled'=>'sometimes|boolean',
   'visuals.*.hotspots.*.collectible_flag'=>['sometimes','nullable',\Illuminate\Validation\Rule::in(array_column($story->game_flags??[],'key'))],
   'visuals.*.hotspots.*.action_cursor'=>'sometimes|in:auto,pointer,grab,help,alias,crosshair,zoom-in,not-allowed,default',
   'visuals.*.hotspots.*.cursor'=>'sometimes|in:auto,pointer,grab,help,alias,crosshair,zoom-in,not-allowed,default',
   'visuals.*.hotspots.*.availability_enabled'=>'sometimes|boolean',
   'visuals.*.hotspots.*.required_items'=>'sometimes|array|max:100',
   'visuals.*.hotspots.*.required_items.*'=>'required|game_id',
   'visuals.*.hotspots.*.unavailable_text'=>'sometimes|nullable|string|max:3000',
   'visuals.*.hotspots.*.state_description_immediate'=>'sometimes|boolean',
   'visuals.*.hotspots.*.state_description'=>'sometimes|nullable|string|max:3000',
   'visuals.*.hotspots.*.state_prompt'=>'sometimes|nullable|string|max:3000',
   'visuals.*.hotspots.*.state_asset_id'=>'sometimes|nullable|integer',
   'visuals.*.hotspots.*.state_flag'=>['sometimes','nullable',\Illuminate\Validation\Rule::in(array_column($story->game_flags??[],'key'))],
   'visuals.*.hotspots.*.overlay_bounds'=>'sometimes|array:x,y,width,height',
   'visuals.*.hotspots.*.overlay_bounds.x'=>'required_with:visuals.*.hotspots.*.overlay_bounds|numeric|min:0|max:1',
   'visuals.*.hotspots.*.overlay_bounds.y'=>'required_with:visuals.*.hotspots.*.overlay_bounds|numeric|min:0|max:1',
   'visuals.*.hotspots.*.overlay_bounds.width'=>'required_with:visuals.*.hotspots.*.overlay_bounds|numeric|min:0.005|max:1',
   'visuals.*.hotspots.*.overlay_bounds.height'=>'required_with:visuals.*.hotspots.*.overlay_bounds|numeric|min:0.005|max:1',
   'visuals.*.hotspots.*.overlay_asset_id'=>'sometimes|nullable|integer',
   'visuals.*.hotspots.*.image_size'=>'sometimes|numeric|min:1|max:500',
   'visuals.*.hotspots.*.overlay_alignment'=>'sometimes|in:top,middle,bottom',
   'visuals.*.hotspots.*.id'=>'required|game_id','visuals.*.hotspots.*.label'=>'required|string|max:160','visuals.*.hotspots.*.description'=>'nullable|string|max:3000',
   'visuals.*.hotspots.*.x'=>'required|numeric|min:0|max:1','visuals.*.hotspots.*.y'=>'required|numeric|min:0|max:1',
   'visuals.*.hotspots.*.width'=>'required|numeric|min:0.005|max:1','visuals.*.hotspots.*.height'=>'required|numeric|min:0.005|max:1',
   'visuals.*.hotspots.*.action'=>'required|in:examine,inspect,transition,pickup,pickup_v2,state_v2,inventory,choices,next_page,page,complete',
   'visuals.*.hotspots.*.interaction_text'=>'sometimes|nullable|string|max:3000','visuals.*.hotspots.*.fallback_text'=>'sometimes|nullable|string|max:3000',
   'visuals.*.hotspots.*.inventory_rules'=>'sometimes|array|max:100',
   'visuals.*.hotspots.*.inventory_rules.*'=>'array:object_id,response,target_id,consume,description_position,flag_effects,flag_conditions,allowed',
   'visuals.*.hotspots.*.inventory_rules.*.object_id'=>'nullable|game_id',
   'visuals.*.hotspots.*.inventory_rules.*.response'=>'nullable|string|max:3000',
   'visuals.*.hotspots.*.inventory_rules.*.target_id'=>'nullable|game_id',
   'visuals.*.hotspots.*.inventory_rules.*.allowed'=>'sometimes|boolean',
   'visuals.*.hotspots.*.inventory_rules.*.consume'=>'sometimes|boolean',
   'visuals.*.hotspots.*.choices'=>'sometimes|array|max:20',
   'visuals.*.hotspots.*.choices.*'=>'array:label,response,target_id,description_position,flag_effects',
   'visuals.*.hotspots.*.choices.*.label'=>'required|string|max:160',
   'visuals.*.hotspots.*.choices.*.response'=>'nullable|string|max:3000',
   'visuals.*.hotspots.*.choices.*.target_id'=>'nullable|game_id',
   'visuals.*.hotspots.*.target_scene_id'=>'sometimes|nullable|game_id',
   'visuals.*.hotspots.*.target_page_id'=>'sometimes|nullable|integer',
   'visuals.*.hotspots.*.target_id'=>'nullable|game_id','visuals.*.hotspots.*.object_id'=>'nullable|game_id','visuals.*.hotspots.*.overlay'=>'required|boolean',
   'visuals.*.description_position'=>'sometimes|in:top,bottom,top_left,top_right,bottom_left,bottom_right',
   'visuals.*.description_width'=>'sometimes|integer|in:100,90,80,70,60,50,40',
   'visuals.*.hotspots.*.description_position'=>'sometimes|in:top,bottom,area_top,area_bottom',
   'visuals.*.hotspots.*.inventory_rules.*.description_position'=>'sometimes|in:top,bottom',
   'visuals.*.hotspots.*.choices.*.description_position'=>'sometimes|in:top,bottom,area_top,area_bottom',
  ])->validate();
  $v=$this->restoreListOrder($v,$document);
  foreach($v['visuals'] as &$dialogVisual) {
   if(isset($dialogVisual['auto_advance'])) {
    $dialogVisual['auto_advance']['delay_seconds']??=1;
    if($dialogVisual['kind']!=='scene' || count($dialogVisual['hotspots']) || ($dialogVisual['scene_type']??'normal')==='dialog')$dialogVisual['auto_advance']['enabled']=false;
   }
   if(($dialogVisual['scene_type']??'normal')==='dialog') {
    if($dialogVisual['kind']!=='scene')$this->invalid('Only scenes can contain dialog.');
    $dialogVisual['description']='';
    foreach($dialogVisual['hotspots'] as &$person){
     $person=array_intersect_key($person,array_flip(['id','label','character_id','x','y','width','height','overlay_asset_id','overlay_bounds','default_bounds','default_overlay_bounds','overlay']));
     $person+=['action'=>'pickup_v2','description'=>'','target_id'=>null,'object_id'=>null];
    }unset($person);
    $personIds=array_column($dialogVisual['hotspots'],'id');
    if($pageId)foreach(\App\Models\SceneExtraction::where('story_id',$story->id)->where('story_page_id',$pageId)->where('visual_id',$dialogVisual['id'])->where('mode','characters')->whereNotNull('applied_at')->get() as $plan){
     foreach($plan->outputs as $output)if($output['type']==='layer' && !in_array($output['area_id'],$personIds,true))$this->invalid('Delete the extraction plan before removing an extracted person.');
    }
    foreach($dialogVisual['dialog_frames']??[] as $frame){$ids=array_column($frame['scene_people']??[],'area_id');if(count($ids)!==count(array_unique($ids)))$this->invalid('Each person can have only one override per dialog.');}
    foreach($dialogVisual['dialog_frames']??[] as $frame)foreach($frame['scene_people']??[] as $override)if(!in_array($override['area_id'],$personIds,true))$this->invalid('A dialog scene person no longer exists.');
    $ids=array_column($dialogVisual['dialog_frames']??[],'id');
    if(count($ids)!==count(array_unique($ids)))$this->invalid('Dialog frame IDs must be unique in a scene.');
   }
  }
  unset($dialogVisual);
  foreach($v['visuals'] as &$visual)foreach($visual['hotspots'] as &$area)if(!in_array($area['action'],['pickup','inspect','transition'],true))$area['target_id']=null;
  unset($visual,$area);
  $visuals=collect($v['visuals'])->keyBy('id');
  $assets=collect($v['visuals'])->pluck('asset_id')->merge(collect($v['visuals'])->flatMap(fn($visual)=>collect($visual['hotspots'])->flatMap(fn($h)=>[$h['overlay_asset_id']??null,$h['state_asset_id']??null])))->filter()->unique();
  if($story->assets()->whereIn('id',$assets)->count()!==$assets->count()) $this->invalid('An image does not belong to this story.');
  $pageVisuals=$story->pages()->get()->mapWithKeys(fn($page)=>[$page->id=>$page->id===$pageId?$v['visuals']:($page->visual_document['visuals']??[])]);
  $objects=$pageVisuals->flatten(1)->merge($story->inventory_document['visuals']??[])->merge($v['visuals'])->where('kind','object')->pluck('id')->all();
  $dependencies=[];
  foreach($pageVisuals->flatten(1) as $scene)foreach($scene['hotspots']??[] as $area)if(($area['auto_state']['enabled']??false)&&!empty($area['state_flag']))$dependencies[$area['state_flag']]=array_column($area['auto_state']['flag_conditions']??[],'key');
  $visited=[];$visiting=[];
  $visit=function($key)use(&$visit,&$visited,&$visiting,$dependencies){if(isset($visiting[$key]))$this->invalid('Automatic switch conditions cannot form a circular dependency.');if(isset($visited[$key]))return;$visiting[$key]=true;foreach($dependencies[$key]??[] as $dependency)if(isset($dependencies[$dependency]))$visit($dependency);unset($visiting[$key]);$visited[$key]=true;};
  foreach(array_keys($dependencies) as $key)$visit($key);
  // Drafts may have unfinished interaction links; supplied links must still be valid.
  foreach($visuals as $visual) {
   if($visual['kind']!=='scene' && !empty($visual['skip_rules']))$this->invalid('Only scenes can have skip rules.');
   $advance=$visual['auto_advance']??[];
   if(!empty($advance['enabled']) && !collect($pageVisuals->get($advance['target_page_id']??null,[]))->contains(fn($scene)=>$scene['id']===($advance['target_scene_id']??null) && $scene['kind']==='scene' && $scene['id']!==$visual['id']))$this->invalid('Choose another scene in this story for automatic advance.');
   $skipIds=[];
   foreach($visual['skip_rules']??[] as $rule){
    if(in_array($rule['id'],$skipIds,true))$this->invalid('Duplicate scene skip rule ID.');$skipIds[]=$rule['id'];
    foreach($rule['object_ids'] as $id)if(!in_array($id,$objects,true))$this->invalid('Skip rule items must be objects in this story.');
    if(!empty($rule['target_page_id']) && !$pageVisuals->has($rule['target_page_id']))$this->invalid('Skip destination must belong to this story.');
    if(!empty($rule['target_scene_id']) && !collect($pageVisuals->get($rule['target_page_id']??null,[]))->contains(fn($scene)=>$scene['id']===$rule['target_scene_id'] && $scene['kind']==='scene'))$this->invalid('Skip destination scene must belong to the selected page.');
   }
   $actionIds=[];
   if($visual['kind']==='scene' && count($visual['actions']??[]))$this->invalid('Only objects can have inventory actions.');
   foreach($visual['actions']??[] as $action){
    if(in_array($action['id'],$actionIds,true))$this->invalid('Duplicate object action ID.');$actionIds[]=$action['id'];
    if(!empty($action['target_id']) && !in_array($action['target_id'],$objects,true))$this->invalid('Action replacement must be an object in this game.');
   }
   $ids=[];
   if($visual['kind']==='object' && count($visual['hotspots'])) $this->invalid('Object images cannot contain scene hotspots.');
   foreach($visual['hotspots'] as $h) {
    if (!empty($h['restart_game']) && (empty($h['move_after_examine']) || empty($h['target_page_id']) || empty($h['target_scene_id']))) $this->invalid('Restart needs a destination page and scene.');
    foreach($h['auto_state']['placements']??[] as $condition){
     $location=collect($visual['hotspots'])->firstWhere('id',$condition['area_id']);
     if(!$location||($location['action']??'')!=='pickup_v2'||!in_array($condition['object_id'],$objects,true))$this->invalid('Automatic state conditions must reference a collectible location in this scene and an inventory item in this story.');
    }
    foreach(['original_target','changed_target'] as $field)if(!empty($h['auto_state'][$field])&&!$pageVisuals->flatten(1)->contains(fn($scene)=>($scene['id']??null)===$h['auto_state'][$field]&&($scene['kind']??null)==='scene'))$this->invalid('Automatic state destination must be a scene in this story.');
    foreach($h['auto_state']['flag_conditions']??[] as $condition)if($condition['key']===($h['state_flag']??null))$this->invalid('An automatic switch cannot depend on its own state flag.');

    if(!empty($h['container_parent_id'])){
     $parent=collect($visual['hotspots'])->firstWhere('id',$h['container_parent_id']);$bounds=$h['container_bounds']??null;
     if(!$parent||empty($parent['is_container'])||!empty($parent['container_parent_id'])||$parent['id']===$h['id']||!$bounds)$this->invalid('Container contents must belong to a drawn container on the same scene.');
     if($bounds['x']+$bounds['width']>1.000001||$bounds['y']+$bounds['height']>1.000001)$this->invalid('Keep item areas inside their container.');
    }

    foreach(($h['required_items']??[]) as $id)if(!in_array($id,$objects,true))$this->invalid('Required item must belong to this game.');
    if(!empty($h['target_scene_id'])){
     $destination=$story->pages()->find($h['target_page_id']??null);
     $destinationVisuals=$destination && $destination->id===$pageId?$v['visuals']:($destination?->visual_document['visuals']??[]);
     if(!collect($destinationVisuals)->contains(fn($scene)=>$scene['id']===$h['target_scene_id'] && $scene['kind']==='scene'))$this->invalid('Scene “'.$visual['name'].'”, area “'.$h['label'].'”: the destination scene no longer exists on the selected page. Choose a new destination or change the click action.');
    }
    if(!empty($h['target_page_id']) && !$story->pages()->whereKey($h['target_page_id'])->exists())$this->invalid('Destination page must belong to this story.');
    $ruleObjects=[];
    foreach($h['inventory_rules']??[] as $rule){
     if(!empty($rule['object_id'])){
      if(!in_array($rule['object_id'],$objects,true))$this->invalid('Inventory rule must use an object in this story.');
      if(in_array($rule['object_id'],$ruleObjects,true))$this->invalid('Each inventory object can have only one rule per area.');
      $ruleObjects[]=$rule['object_id'];
     }
    }
    foreach($h['inventory_rules']??[] as $outcome){
     if(!empty($outcome['target_id']) && !$pageVisuals->flatten(1)->contains(fn($scene)=>$scene['id']===$outcome['target_id'] && $scene['kind']==='scene'))$this->invalid('Inventory outcome must target a scene in this story.');
    }
    foreach($h['choices']??[] as $outcome){
     if(!empty($outcome['target_id']) && ($visuals->get($outcome['target_id'])['kind']??null)!=='scene')$this->invalid('Interaction outcome must target a scene on this page.');
    }
    if(in_array($h['id'],$ids,true)) $this->invalid('Duplicate hotspot ID.'); $ids[]=$h['id'];
    if($h['x']+$h['width']>1.000001 || $h['y']+$h['height']>1.000001) $this->invalid('Clickable areas must stay within the image.');
    if(!empty($h['target_id']) && ($visuals->get($h['target_id'])['kind']??null)!=='scene') $this->invalid('Scene target must be a scene on this page.');
    if(!empty($h['object_id']) && !in_array($h['object_id'],$objects,true)) $this->invalid('Object target must be an object in this story.');
   }
  }
  return $v;
 }
 // Wildcard validation creates numeric keys in rule order when optional fields
 // differ between items. Restore list indexes before iterating or JSON encoding.
 private function restoreListOrder(array $validated,array $source): array {
  foreach($validated as $key=>$value)if(is_array($value) && isset($source[$key]) && is_array($source[$key]))$validated[$key]=$this->restoreListOrder($value,$source[$key]);
  if(array_is_list($source)){ksort($validated,SORT_NUMERIC);return array_values($validated);}
  return $validated;
 }
 private function invalid(string $message): void {throw ValidationException::withMessages(['visuals'=>$message]);}
}

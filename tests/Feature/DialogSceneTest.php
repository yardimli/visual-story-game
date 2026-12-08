<?php
namespace Tests\Feature;
use App\Models\{User,Story,StoryCharacter};
use App\Services\AudioDrafts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
class DialogSceneTest extends TestCase {
 use RefreshDatabase;
 private function setupDialog():array {
  $u=User::factory()->create();$this->actingAs($u);
  $s=Story::create(['user_id'=>$u->id,'title'=>'Dialog story','premise'=>'Talk']);
  $p=$s->pages()->create(['position'=>1,'title'=>'Meeting']);
  $a=$s->assets()->create(['name'=>'Smile','path'=>'smile.png','mime'=>'image/png','bytes'=>1,'role'=>'character']);
  $c=StoryCharacter::create(['id'=>(string)Str::uuid(),'story_id'=>$s->id,'name'=>'Mira','description'=>'A traveller','views'=>[['label'=>'Smile','asset_id'=>$a->id]]]);
  $frame=['id'=>(string)Str::uuid(),'character_id'=>$c->id,'asset_id'=>$a->id,'text'=>'We should follow the path.','sound_id'=>null];
  $doc=['visuals'=>[['id'=>(string)Str::uuid(),'name'=>'Conversation','kind'=>'scene','scene_type'=>'dialog','asset_id'=>null,'prompt'=>'Forest','description'=>'Should not appear','hotspots'=>[],'dialog_frames'=>[$frame]]]];
  return [$s,$p,$c,$a,$doc];
 }
 public function test_normal_scene_auto_advance_validates_destination_delay_and_disables_with_areas():void {
  [$s,$p,$c,$a,$doc]=$this->setupDialog();
  $scene=&$doc['visuals'][0];$scene['scene_type']='normal';unset($scene['dialog_frames']);
  $target=$scene;$target['id']=(string)Str::uuid();$target['name']='Next';$doc['visuals'][]=$target;
  $scene['auto_advance']=['enabled'=>true,'target_page_id'=>$p->id,'target_scene_id'=>$target['id']];
  $save=fn($document)=>$this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$document]);
  $save($doc)->assertOk();
  $this->assertSame(1,$p->fresh()->visual_document['visuals'][0]['auto_advance']['delay_seconds']);
  $scene['auto_advance']['delay_seconds']=-1;$save($doc)->assertUnprocessable();
  $scene['auto_advance']['delay_seconds']=2;
  $scene['auto_advance']['target_scene_id']=(string)Str::uuid();$save($doc)->assertUnprocessable();
  $scene['auto_advance']['target_scene_id']=$target['id'];
  $scene['hotspots']=[['id'=>(string)Str::uuid(),'label'=>'Look','overlay'=>false,'action'=>'examine','description'=>'Look around','x'=>0,'y'=>0,'width'=>0.1,'height'=>0.1]];
  $save($doc)->assertOk();
  $this->assertFalse($p->fresh()->visual_document['visuals'][0]['auto_advance']['enabled']);
 }

 public function test_scene_description_position_and_width_round_trip():void {
  [$s,$p,$c,$a,$doc]=$this->setupDialog();$doc['visuals'][0]['scene_type']='normal';unset($doc['visuals'][0]['dialog_frames']);
  foreach(['top','bottom','top_left','top_right','bottom_left','bottom_right'] as $position){
   $doc['visuals'][0]['description_position']=$position;$doc['visuals'][0]['description_width']=70;
   $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertOk();
   $this->assertSame($position,$p->fresh()->visual_document['visuals'][0]['description_position']);
   $this->assertSame(70,$p->fresh()->visual_document['visuals'][0]['description_width']);
  }
  $doc['visuals'][0]['description_width']=35;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertUnprocessable();
 }

 public function test_scene_video_mute_round_trips_to_player():void {
  [$s,$p,$c,$a,$doc]=$this->setupDialog();$doc['visuals'][0]['intro_video_muted']=true;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertOk();
  $this->assertTrue($p->fresh()->visual_document['visuals'][0]['intro_video_muted']);
  $this->get(route('stories.play',[$s,'page'=>$p->id]))->assertOk()->assertViewHas('game',fn($game)=>$game['pages'][0]['visuals'][0]['intro_video_muted']===true);
 }

 public function test_dialog_delay_is_saved_and_validated():void {
  [$s,$p,$c,$a,$doc]=$this->setupDialog();
  $doc['visuals'][0]['dialog_delay_ms']=1200;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertOk();
  $this->assertSame(1200,$p->fresh()->visual_document['visuals'][0]['dialog_delay_ms']);
  foreach([-1,1.5,60001] as $delay){
   $doc['visuals'][0]['dialog_delay_ms']=$delay;
   $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertUnprocessable();
  }
 }
 public function test_background_loop_range_persists_and_rejects_reversed_times():void {
  [$s,$p,$c,$a,$doc]=$this->setupDialog();
  $doc['visuals'][0]['background_video_start']=0.5;
  $doc['visuals'][0]['background_video_end']=5.125;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertOk();
  $this->assertEquals(5.125,$p->fresh()->visual_document['visuals'][0]['background_video_end']);
  $doc['visuals'][0]['background_video_end']=0.25;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertUnprocessable();
  $doc['visuals'][0]['background_video_end']=null;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertOk();
 }
 public function test_background_video_settings_validate_and_reach_player():void {
  [$s,$p,$c,$a,$doc]=$this->setupDialog();
  $doc['visuals'][0]['background_video_enabled']=true;$doc['visuals'][0]['background_video_muted']=true;$doc['visuals'][0]['background_video_loops']=3;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertOk();
  $this->get(route('stories.play',[$s,'page'=>$p->id]))->assertOk()->assertViewHas('game',fn($game)=>$game['pages'][0]['visuals'][0]['background_video_loops']===3);
  foreach([0,100,1.5] as $count){$doc['visuals'][0]['background_video_loops']=$count;$this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertUnprocessable();}
  $doc['visuals'][0]['background_video_loops']=99;$doc['visuals'][0]['background_video_id']=(string)Str::uuid();
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertUnprocessable();
 }

 public function test_dialog_round_trips_with_references_audio_drafts_and_player():void {
  [$s,$p,$c,$a,$doc]=$this->setupDialog();
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertOk();
  $this->getJson(route('visuals.show',[$s,$p]))->assertOk()->assertJsonPath('document.visuals.0.scene_type','dialog')->assertJsonPath('document.visuals.0.description','')->assertJsonPath('document.visuals.0.dialog_frames.0.character_id',$c->id);
  $this->assertContains($doc['visuals'][0]['dialog_frames'][0]['text'],array_column(app(AudioDrafts::class)->missing($s->fresh()),'source_text'));
  $this->get(route('stories.play',[$s,'page'=>$p->id]))->assertOk()->assertSee('dialog-scene-forward')->assertViewHas('game',fn($game)=>$game['characters'][0]['id']===$c->id && $game['pages'][0]['visuals'][0]['dialog_frames'][0]['asset_id']===$a->id);
  $this->get(route('stories.edit',[$s,'page'=>$p->id,'tab'=>'visuals']))->assertOk()->assertSee('+ Dialog scene')->assertSee('Dialog frames');
 }
 public function test_dialog_rejects_foreign_character_image_and_audio():void {
  [$s,$p,$c,$a,$doc]=$this->setupDialog();
  foreach(['character_id'=>(string)Str::uuid(),'asset_id'=>999999,'sound_id'=>999999] as $field=>$value){
   $bad=$doc;$bad['visuals'][0]['dialog_frames'][0][$field]=$value;
   $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$bad])->assertUnprocessable();
  }
  $this->assertSame(1,$p->fresh()->visual_revision);
 }
 public function test_dialog_layout_round_trips_and_player_receives_full_names():void {
  [$s,$p,$c,$a,$doc]=$this->setupDialog();$c->update(['full_name'=>'Mira Dawn']);
  $layout=['name_format'=>'full_name','name_position'=>'label','portrait_position'=>'characters','characters'=>[['character_id'=>$c->id,'position'=>'right']]];
  $doc['visuals'][0]['dialog_layout']=$layout;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertOk();
  $this->assertSame($layout,$p->fresh()->visual_document['visuals'][0]['dialog_layout']);
  $this->get(route('stories.play',[$s,'page'=>$p->id]))->assertOk()->assertViewHas('game',fn($game)=>$game['characters'][0]['full_name']==='Mira Dawn' && $game['pages'][0]['visuals'][0]['dialog_layout']===$layout);
  $doc['visuals'][0]['dialog_layout']['characters'][0]['character_id']=(string)Str::uuid();
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertUnprocessable();
  $doc['visuals'][0]['dialog_layout']=$layout;$doc['visuals'][0]['dialog_layout']['portrait_position']='invalid';
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertUnprocessable();
 }

}

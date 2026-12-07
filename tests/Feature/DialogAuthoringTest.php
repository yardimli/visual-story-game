<?php
namespace Tests\Feature;
use App\Models\{Story,User,StoryCharacter};
use App\Services\CompanionChanges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
class DialogAuthoringTest extends TestCase {
 use RefreshDatabase;
 private function project():array {
  Queue::fake();$u=User::factory()->create();$this->actingAs($u);
  $s=Story::create(['user_id'=>$u->id,'title'=>'Talk','premise'=>'Meeting']);
  $a=$s->assets()->create(['name'=>'Portrait','path'=>'portrait.png','mime'=>'image/png','bytes'=>1,'role'=>'character']);
  $c=StoryCharacter::create(['id'=>(string)Str::uuid(),'story_id'=>$s->id,'name'=>'Mira','views'=>[['label'=>'Smile','asset_id'=>$a->id]]]);
  $d=StoryCharacter::create(['id'=>(string)Str::uuid(),'story_id'=>$s->id,'name'=>'Ren','views'=>[]]);
  $scene=['id'=>(string)Str::uuid(),'kind'=>'scene','scene_type'=>'dialog','name'=>'Meeting','asset_id'=>null,'hotspots'=>[],'dialog_layout'=>['portrait_position'=>'right'],'dialog_frames'=>[['id'=>(string)Str::uuid(),'character_id'=>$c->id,'asset_id'=>$a->id,'text'=>'Existing opening.','sound_id'=>null]]];
  $p=$s->pages()->create(['position'=>1,'title'=>'Start','visual_document'=>['visuals'=>[$scene]]]);
  return [$s->refresh(),$p->refresh(),$scene,$c,$d,$a];
 }
 private function review($s,$p,$scene,$frames) {
  $proposal=['_chat_scope'=>['page_id'=>$p->id,'visual_id'=>$scene['id'],'hotspot_id'=>null],'changes'=>[['scope'=>'dialog','page_id'=>$p->id,'visual_id'=>$scene['id'],'fields'=>['frames'=>$frames]]]];
  $proposal['_review']=app(CompanionChanges::class)->prepare($s,$proposal);
  return $s->messages()->create(['role'=>'assistant','content'=>'Proposed exchange','revision'=>$s->revision,'proposal'=>$proposal]);
 }
 public function test_review_appends_an_ordered_exchange_without_changing_existing_frames_or_layout():void {
  [$s,$p,$scene,$c,$d,$a]=$this->project();
  $message=$this->review($s,$p,$scene,[['character_id'=>$c->id,'text'=>'Will you come?'],['character_id'=>$d->id,'text'=>'Yes, I will.'],['character_id'=>$c->id,'text'=>'Then follow me.','asset_id'=>$a->id]]);
  $this->assertSame($scene,$p->fresh()->visual_document['visuals'][0]);
  $item=$message->proposal['_review']['items'][0];$this->assertSame(['Mira','Ren','Mira'],array_column($item['preview_after'],'speaker'));
  $this->postJson(route('companion.changes',[$s,$message]),['selected'=>[0]])->assertOk();
  $saved=$p->fresh()->visual_document['visuals'][0];
  $this->assertSame($scene['dialog_frames'][0],$saved['dialog_frames'][0]);$this->assertSame($scene['dialog_layout'],$saved['dialog_layout']);
  $this->assertSame(['Existing opening.','Will you come?','Yes, I will.','Then follow me.'],array_column($saved['dialog_frames'],'text'));
  $this->assertSame($a->id,$saved['dialog_frames'][1]['asset_id']);$this->assertNull($saved['dialog_frames'][2]['asset_id']);
  $this->assertCount(4,array_unique(array_column($saved['dialog_frames'],'id')));
  $this->assertDatabaseCount('audio_generations',0);$this->assertDatabaseCount('image_generations',0);Queue::assertNothingPushed();
 }
 public function test_one_line_can_be_reviewed_but_cannot_overwrite_a_concurrent_scene_edit():void {
  [$s,$p,$scene,$c]=$this->project();$message=$this->review($s,$p,$scene,[['character_id'=>$c->id,'text'=>'One more line.']]);
  $p->increment('visual_revision');
  $this->postJson(route('companion.changes',[$s,$message]),['selected'=>[0]])->assertUnprocessable();
  $this->assertCount(1,$p->fresh()->visual_document['visuals'][0]['dialog_frames']);
 }
 public function test_new_dialog_scene_assigns_frame_ids_without_model_generated_ids():void {
  [$s,$p,$scene,$c]=$this->project();
  $proposal=['changes'=>[['scope'=>'create_visual','page_id'=>$p->id,'fields'=>['name'=>'New exchange','kind'=>'scene','scene_type'=>'dialog','hotspots'=>[],'dialog_frames'=>[['character_id'=>$c->id,'text'=>'Welcome.']]]]]];
  $proposal['_review']=app(CompanionChanges::class)->prepare($s,$proposal);
  $message=$s->messages()->create(['role'=>'assistant','content'=>'Proposed scene','proposal'=>$proposal]);
  $this->postJson(route('companion.changes',[$s,$message]),['selected'=>[0]])->assertOk();
  $saved=$p->fresh()->visual_document['visuals'][1];$this->assertTrue(Str::isUuid($saved['id']));$this->assertTrue(Str::isUuid($saved['dialog_frames'][0]['id']));
 }
 public function test_invalid_speakers_and_cross_scene_changes_are_rejected():void {
  [$s,$p,$scene,$c]=$this->project();
  foreach([['character_id'=>(string)Str::uuid(),'text'=>'Invalid'],['character_id'=>$c->id,'text'=>'Bad image','asset_id'=>999999]] as $frame){
   try{$this->review($s,$p,$scene,[$frame]);$this->fail('Invalid references accepted');}catch(ValidationException $e){$this->assertNotEmpty($e->errors());}
  }
  $proposal=['_chat_scope'=>['page_id'=>$p->id,'visual_id'=>(string)Str::uuid(),'hotspot_id'=>null],'changes'=>[['scope'=>'dialog','page_id'=>$p->id,'visual_id'=>$scene['id'],'fields'=>['frames'=>[['character_id'=>$c->id,'text'=>'Wrong scene']]]]]];
  $this->expectException(ValidationException::class);app(CompanionChanges::class)->prepare($s,$proposal);
 }
}

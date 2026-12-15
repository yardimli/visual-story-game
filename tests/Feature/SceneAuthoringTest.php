<?php
namespace Tests\Feature;
use App\Models\{User,Story,Asset,ImageGeneration};
use App\Jobs\GenerateSceneImage;
use App\Services\OpenRouter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache,Http,Queue,Storage};
use Illuminate\Support\Str;
use Tests\TestCase;
class SceneAuthoringTest extends TestCase {
 use RefreshDatabase;
 public function test_immediate_switch_description_setting_round_trips():void {
  [$u,$s,$p,$doc]=$this->setupScene();
  $doc['visuals'][0]['hotspots'][0]['action']='state_v2';
  foreach([true,false] as $enabled){
   $doc['visuals'][0]['hotspots'][0]['state_description_immediate']=$enabled;
   $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertOk();
   $this->getJson(route('visuals.show',[$s,$p]))->assertOk()->assertJsonPath('document.visuals.0.hotspots.0.state_description_immediate',$enabled);
  }
  $doc['visuals'][0]['hotspots'][0]['state_description_immediate']='invalid';
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertUnprocessable();
 }
 public function test_scene_order_survives_save_and_reload():void {
  [$u,$s,$p,$doc]=$this->setupScene();
  $first=$doc['visuals'][0];$first['hotspots']=[];$first['sound_id']='silent';
  $second=$first;unset($second['sound_id']);$second['id']=(string)Str::uuid();$second['name']='Second scene';
  $third=$second;$third['id']=(string)Str::uuid();$third['name']='Third scene';
  $p->update(['visual_document'=>['visuals'=>[$first,$second,$third]]]);
  foreach([[$third,$first,$second],[$second,$third,$first]] as $order){
   $ids=array_column($order,'id');
   $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>['visuals'=>$order]])->assertOk();
   $this->assertSame($ids,array_column($p->fresh()->visual_document['visuals'],'id'));
   $this->assertSame($ids,array_column($this->getJson(route('visuals.show',[$s,$p]))->assertOk()->json('document.visuals'),'id'));
  }
 }
 public function test_clickable_area_order_with_optional_settings_survives_reload():void {
  [$u,$s,$p,$doc]=$this->setupScene();
  $first=$doc['visuals'][0]['hotspots'][0];$first['sound_id']='silent';
  $second=$first;unset($second['sound_id']);$second['id']=(string)Str::uuid();$second['label']='Second area';
  $doc['visuals'][0]['hotspots']=[$second,$first];
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->visual_revision,'document'=>$doc])->assertOk();
  $saved=$this->getJson(route('visuals.show',[$s,$p]))->assertOk()->json('document.visuals.0.hotspots');
  $this->assertTrue(array_is_list($saved));
  $this->assertSame([$second['id'],$first['id']],array_column($saved,'id'));
 }
 public function test_explicit_interaction_flow_and_custom_dual_labels_round_trip():void {
  [$u,$s,$p,$doc]=$this->setupScene();
  $h=&$doc['visuals'][0]['hotspots'][0];
  $h['click_behavior']='text';$h['action_preset']='custom_dual';$h['action_label']='Pull';$h['changed_action_label']='Push';$h['changed_unavailable_text']='It will not budge.';$h['state_description']='It is pulled out.';
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->visual_revision,'document'=>$doc])->assertOk();
  $saved=$p->fresh()->visual_document['visuals'][0]['hotspots'][0];
  foreach(['click_behavior','action_preset','action_label','changed_action_label','changed_unavailable_text','state_description'] as $key)$this->assertSame($h[$key],$saved[$key]);
  $h['click_behavior']='unknown';
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertUnprocessable();
 }
 public function test_inventory_action_flags_persist_and_reject_unknown_keys():void {
  [$u,$s,$p,$doc]=$this->setupScene();$s->update(['game_flags'=>[['key'=>'letter_read','label'=>'Letter read','initial'=>false]]]);
  $doc['visuals'][1]['actions']=[['id'=>(string)Str::uuid(),'label'=>'Read','target_id'=>$doc['visuals'][1]['id'],'flag_effects'=>[['key'=>'letter_read','value'=>true]]]];
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->visual_revision,'document'=>$doc])->assertOk();
  $this->assertSame('letter_read',$s->fresh()->inventory_document['visuals'][0]['actions'][0]['flag_effects'][0]['key']);
  $doc['visuals'][1]['actions'][0]['flag_effects'][0]['key']='unknown';
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertUnprocessable();
 }
 public function test_automatic_switch_conditions_and_cross_page_destination_are_saved():void {
  [$u,$s,$p,$doc]=$this->setupScene();
  $s->update(['game_flags'=>[['key'=>'open','name'=>'Open','initial'=>false]]]);
  $location=$doc['visuals'][0]['hotspots'][0];$location['action']='pickup_v2';
  $switch=$location;$switch['id']=(string)Str::uuid();$switch['action']='state_v2';$switch['state_flag']='open';
  $destination=(string)Str::uuid();$s->pages()->create(['position'=>2,'title'=>'Inside','visual_document'=>['visuals'=>[['id'=>$destination,'kind'=>'scene','name'=>'Inside','hotspots'=>[]]]]]);
  $switch['auto_state']=['enabled'=>true,'sticky'=>false,'placements'=>[['area_id'=>$location['id'],'object_id'=>$location['object_id']]],'flag_conditions'=>[],'original_target'=>null,'changed_target'=>$destination];
  $doc['visuals'][0]['hotspots']=[$location,$switch];
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->visual_revision,'document'=>$doc])->assertOk();
  $this->assertSame($destination,$p->fresh()->visual_document['visuals'][0]['hotspots'][1]['auto_state']['changed_target']);
  $doc['visuals'][0]['hotspots'][1]['auto_state']['placements'][0]['area_id']=(string)Str::uuid();
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertUnprocessable();
 }
 private function setupScene(): array {
  $u=User::factory()->create();$u->forceFill(['openrouter_key'=>'test-personal'])->save();$this->actingAs($u);
  $s=Story::create(['user_id'=>$u->id,'title'=>'Silent House','premise'=>'Find the key.']);$p=$s->pages()->create(['position'=>1,'title'=>'Porch']);
  $scene=['id'=>(string)Str::uuid(),'name'=>'Porch without note','kind'=>'scene','asset_id'=>null,'prompt'=>'A porch without a note','hotspots'=>[]];
  $object=['id'=>(string)Str::uuid(),'name'=>'Note','kind'=>'object','asset_id'=>null,'prompt'=>'A readable note','hotspots'=>[]];
  $h=['id'=>(string)Str::uuid(),'label'=>'Read note','description'=>'The rose guards the key.','x'=>0.1,'y'=>0.2,'width'=>0.2,'height'=>0.2,'action'=>'inspect','target_id'=>null,'object_id'=>$object['id'],'overlay'=>true];
  $scene['hotspots'][]=$h;$doc=['visuals'=>[$scene,$object]];$p->update(['visual_document'=>$doc]);
  config(['story.openrouter_providers'=>['openai']]);
  Cache::put('openrouter.image-models',[['id'=>'openai/image','name'=>'Image','architecture'=>['output_modalities'=>['image']]]],60);
  Cache::put('openrouter.image-endpoints.'.hash('sha256','openai/image'),[['provider_tag'=>'openai','supported_parameters'=>['input_references'=>['type'=>'range','max'=>2],'quality'=>['type'=>'enum','values'=>['high']]],'pricing'=>[['billable'=>'output_image','unit'=>'image','cost_usd'=>0.05]]]],60);
  return [$u,$s,$p->fresh(),$doc];
 }
 public function test_area_image_size_and_independent_bounds_are_saved_and_validated():void {
  [$u,$s,$p,$doc]=$this->setupScene();$h=&$doc['visuals'][0]['hotspots'][0];$h['action']='pickup_v2';$h['image_size']=175;$h['image_bounds']=['x'=>.1,'y'=>.2,'width'=>.3,'height'=>.4];
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->visual_revision,'document'=>$doc])->assertOk();
  $saved=$p->fresh()->visual_document['visuals'][0]['hotspots'][0];$this->assertEquals(175,$saved['image_size']);$this->assertEquals($h['image_bounds'],$saved['image_bounds']);
  $h['image_size']=0;$this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertUnprocessable();
 }
 public function test_inventory_outcomes_allow_other_pages_and_clear_deleted_destinations():void {
  [$u,$s,$p,$doc]=$this->setupScene();$target=$doc['visuals'][0];$target['id']=(string)Str::uuid();$target['hotspots']=[];
  $other=$s->pages()->create(['position'=>2,'title'=>'Hall','visual_document'=>['visuals'=>[$target]]]);
  $h=&$doc['visuals'][0]['hotspots'][0];$h['action']='inventory';$h['inventory_rules']=[['object_id'=>$doc['visuals'][1]['id'],'response'=>'Opened','target_id'=>$target['id'],'consume'=>false]];
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->visual_revision,'document'=>$doc])->assertOk();
  $this->assertSame($target['id'],$p->fresh()->visual_document['visuals'][0]['hotspots'][0]['inventory_rules'][0]['target_id']);
  $h['inventory_rules'][0]['target_id']=(string)Str::uuid();
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertUnprocessable();
  $remaining=$target;$remaining['id']=(string)Str::uuid();
  $this->putJson(route('visuals.update',[$s,$other]),['revision'=>$other->fresh()->visual_revision,'document'=>['visuals'=>[$remaining]]])->assertOk();
  $this->assertNull($p->fresh()->visual_document['visuals'][0]['hotspots'][0]['inventory_rules'][0]['target_id']);
 }
 public function test_deleting_scene_clears_incoming_page_destinations_and_skip_rules():void {
  [$u,$s,$p,$doc]=$this->setupScene();$deleted=$doc['visuals'][0]['id'];$remaining=$doc['visuals'][0];$remaining['id']=(string)Str::uuid();$remaining['name']='Remaining';
  $remaining['hotspots'][0]['action']='page';$remaining['hotspots'][0]['object_id']=null;$remaining['hotspots'][0]['target_page_id']=$p->id;$remaining['hotspots'][0]['target_scene_id']=$deleted;
  $remaining['skip_rules']=[['id'=>(string)Str::uuid(),'object_ids'=>[],'target_page_id'=>$p->id,'target_scene_id'=>$deleted]];
  $doc['visuals'][]=$remaining;$p->update(['visual_document'=>$doc]);
  $other=$s->pages()->create(['position'=>2,'title'=>'Other','visual_document'=>['visuals'=>[$remaining]]]);$before=$other->fresh()->visual_revision;
  $doc['visuals']=array_values(array_filter($doc['visuals'],fn($v)=>$v['id']!==$deleted));
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->visual_revision,'document'=>$doc])->assertOk();
  foreach([$p->fresh(),$other->fresh()] as $saved){$v=collect($saved->visual_document['visuals'])->firstWhere('id',$remaining['id']);$this->assertNull($v['hotspots'][0]['target_scene_id']);$this->assertNull($v['hotspots'][0]['target_page_id']);$this->assertSame('examine',$v['hotspots'][0]['action']);$this->assertFalse($v['hotspots'][0]['move_after_examine']);$this->assertSame([],$v['skip_rules']);}
  $this->assertSame($before+1,$other->fresh()->visual_revision);
  $this->putJson(route('visuals.update',[$s,$other]),['revision'=>$before,'document'=>$other->visual_document])->assertUnprocessable();
 }
 public function test_examine_options_and_second_action_requirements_save_and_validate():void {
  [$u,$s,$p,$doc]=$this->setupScene();$s->update(['game_flags'=>[['key'=>'envelope_read','label'=>'Envelope read','initial'=>false]]]);
  $h=&$doc['visuals'][0]['hotspots'][0];$h['cursor']='help';$h['action_cursor']='grab';$h['action']='examine';$h['show_object']=true;$h['move_after_examine']=true;$h['target_page_id']=$p->id;$h['target_scene_id']=$doc['visuals'][0]['id'];
  $h['action_requirements']=['availability_enabled'=>true,'flag_conditions'=>[['key'=>'envelope_read','value'=>true]],'required_items'=>[$doc['visuals'][1]['id']],'unavailable_text'=>'Read the envelope and find the key first.'];
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->visual_revision,'document'=>$doc])->assertOk();
  $stored=$p->fresh()->visual_document['visuals'][0]['hotspots'][0];$this->assertSame('help',$stored['cursor']);$this->assertSame('grab',$stored['action_cursor']);$this->assertArrayNotHasKey('action_requirements',$stored);foreach($h['action_requirements'] as $key=>$value)$this->assertSame($value,$stored[$key]);$this->assertArrayNotHasKey('show_object',$stored);$this->assertTrue($stored['move_after_examine']);
  $h['action_requirements']['flag_conditions'][0]['key']='missing';$this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertUnprocessable();
  $h['action_requirements']['flag_conditions']=[];$h['action_requirements']['required_items']=[(string)Str::uuid()];$this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->fresh()->visual_revision,'document'=>$doc])->assertUnprocessable();
 }
 public function test_pickup_accepts_other_page_objects_but_rejects_foreign_story_objects(): void {
  [$u,$s,$p,$doc]=$this->setupScene();
  $key=['id'=>(string)Str::uuid(),'name'=>'Brass key','kind'=>'object','asset_id'=>null,'hotspots'=>[]];
  $s->pages()->create(['position'=>2,'title'=>'Garden','visual_document'=>['visuals'=>[$key]]]);
  $doc['visuals'][0]['hotspots'][0]['action']='pickup';
  $doc['visuals'][0]['hotspots'][0]['object_id']=$key['id'];
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->visual_revision,'document'=>$doc])->assertOk();
  $this->assertSame($key['id'],$p->fresh()->visual_document['visuals'][0]['hotspots'][0]['object_id']);
  $foreign=Story::create(['user_id'=>$u->id,'title'=>'Other game','premise'=>'Other story']);
  $key['id']=(string)Str::uuid();
  $foreign->pages()->create(['position'=>1,'title'=>'Other garden','visual_document'=>['visuals'=>[$key]]]);
  $doc['visuals'][0]['hotspots'][0]['object_id']=$key['id'];
  $this->expectException(\Illuminate\Validation\ValidationException::class);
  app(\App\Services\SceneDocument::class)->validate($s,$doc,$p->id);
 }
 public function test_inventory_rules_accept_other_page_items_but_reject_unknown_objects(): void {
  [$u,$s,$p,$doc]=$this->setupScene();
  $key=['id'=>(string)Str::uuid(),'name'=>'Earlier key','kind'=>'object','asset_id'=>null,'hotspots'=>[]];
  $s->pages()->create(['position'=>2,'title'=>'Key page','visual_document'=>['visuals'=>[$key]]]);
  $doc['visuals'][0]['hotspots'][0]['action']='inventory';
  $doc['visuals'][0]['hotspots'][0]['inventory_rules']=[['object_id'=>$key['id'],'response'=>'Unlocked','target_id'=>null,'consume'=>false]];
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->visual_revision,'document'=>$doc])->assertOk();
  $this->assertSame($key['id'],$p->fresh()->visual_document['visuals'][0]['hotspots'][0]['inventory_rules'][0]['object_id']);
  $doc['visuals'][0]['hotspots'][0]['inventory_rules'][0]['object_id']=(string)Str::uuid();
  $this->expectException(\Illuminate\Validation\ValidationException::class);
  app(\App\Services\SceneDocument::class)->validate($s,$doc,$p->id);
 }
 public function test_area_image_alignment_is_saved_and_foreign_assets_are_rejected(): void {
  [$u,$s,$p,$doc]=$this->setupScene();
  $doc['visuals'][0]['dialog_background']='#123456';$doc['visuals'][0]['dialog_border']='#aabbcc';$doc['visuals'][0]['dialog_footer']='#345678';$doc['visuals'][0]['hotspots'][0]['use_item_description']=true;
  $doc['visuals'][0]['hotspots'][0]['description_position']='area_bottom';
  $doc['visuals'][0]['hotspots'][0]['animate_hover_text']=true;
  $doc['visuals'][0]['hotspots'][0]['overlay_always']=false;
  $doc['visuals'][0]['hotspots'][0]['show_hover_text']=false;
  $doc['visuals'][0]['hotspots'][0]['overlay_alignment']='bottom';
  $doc['visuals'][0]['hotspots'][0]['overlay_asset_id']=null;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>$p->visual_revision,'document'=>$doc])->assertOk();
  $this->assertSame('area_bottom',$p->fresh()->visual_document['visuals'][0]['hotspots'][0]['description_position']);
  $this->assertTrue($p->fresh()->visual_document['visuals'][0]['hotspots'][0]['animate_hover_text']);
  $this->assertFalse($p->fresh()->visual_document['visuals'][0]['hotspots'][0]['overlay_always']);
  $this->assertFalse($p->fresh()->visual_document['visuals'][0]['hotspots'][0]['show_hover_text']);
  $this->assertSame('#123456',$p->fresh()->visual_document['visuals'][0]['dialog_background']);
  $this->assertArrayNotHasKey('use_item_description',$p->fresh()->visual_document['visuals'][0]['hotspots'][0]);
  $this->assertSame('bottom',$p->fresh()->visual_document['visuals'][0]['hotspots'][0]['overlay_alignment']);
  $doc['visuals'][0]['hotspots'][0]['overlay_asset_id']=999999;
  $this->expectException(\Illuminate\Validation\ValidationException::class);
  app(\App\Services\SceneDocument::class)->validate($s,$doc,$p->id);
 }
 public function test_scene_skip_rules_validate_story_objects_and_destination_scene(): void {
  [$u,$s,$p,$doc]=$this->setupScene();
  $other=$s->pages()->create(['position'=>2,'title'=>'Empty porch','visual_document'=>['visuals'=>[$doc['visuals'][0]]]]);
  $doc['visuals'][0]['skip_rules']=[['id'=>(string)Str::uuid(),'object_ids'=>[$doc['visuals'][1]['id']],'target_page_id'=>$other->id,'target_scene_id'=>$doc['visuals'][0]['id']]];
  $result=app(\App\Services\SceneDocument::class)->validate($s,$doc,$p->id);
  $this->assertSame($doc['visuals'][0]['skip_rules'],$result['visuals'][0]['skip_rules']);
  $doc['visuals'][0]['skip_rules'][0]['object_ids']=[(string)Str::uuid()];
  $this->expectException(\Illuminate\Validation\ValidationException::class);
  app(\App\Services\SceneDocument::class)->validate($s,$doc,$p->id);
 }
 public function test_description_positions_round_trip_and_reject_invalid_values(): void {
  [$u,$s,$p,$doc]=$this->setupScene();
  $doc['visuals'][0]['description_position']='bottom';
  $doc['visuals'][0]['hotspots'][0]['description_position']='top';
  $doc['visuals'][0]['hotspots'][0]['choices']=[['label'=>'Enter','response'=>'Welcome','target_id'=>null,'description_position'=>'bottom']];
  $result=app(\App\Services\SceneDocument::class)->validate($s,$doc);
  $this->assertSame('bottom',$result['visuals'][0]['description_position']);
  $this->assertSame('bottom',$result['visuals'][0]['hotspots'][0]['choices'][0]['description_position']);
  $doc['visuals'][0]['description_position']='left';
  $this->expectException(\Illuminate\Validation\ValidationException::class);
  app(\App\Services\SceneDocument::class)->validate($s,$doc);
 }
 public function test_next_page_action_and_ordered_preview_pages(): void {
  [$u,$s,$p,$doc]=$this->setupScene();
  $doc['visuals'][0]['hotspots'][0]['action']='next_page';
  $validated=app(\App\Services\SceneDocument::class)->validate($s,$doc);
  $this->assertSame('next_page',$validated['visuals'][0]['hotspots'][0]['action']);
  $next=$s->pages()->create(['position'=>3,'title'=>'Inside','visual_document'=>['visuals'=>[]]]);
  $removed=$s->pages()->create(['position'=>2,'title'=>'Removed']);$removed->delete();
  $this->getJson(route('visuals.show',[$s,$p]))->assertOk()->assertJsonPath('page_id',$p->id)->assertJsonCount(2,'preview_pages')->assertJsonPath('preview_pages.1.id',$next->id);
 }
 public function test_switch_images_link_to_every_scene_using_them_without_duplicate_links(): void {
  [$u,$s,$p,$doc]=$this->setupScene();
  $image=$s->assets()->create(['name'=>'Open door','path'=>'door.png','mime'=>'image/png','bytes'=>1]);
  $scene=$doc['visuals'][0];
  $scene['hotspots'][0]['state_asset_id']=$image->id;
  $scene['hotspots'][0]['overlay_asset_id']=$image->id;
  $p->update(['visual_document'=>['visuals'=>[$scene]]]);
  $scene['id']=(string)Str::uuid();$scene['name']='Another doorway';
  $other=$s->pages()->create(['position'=>2,'title'=>'Other','visual_document'=>['visuals'=>[$scene]]]);
  $response=$this->getJson(route('visuals.show',[$s,$p]))->assertOk();
  $asset=collect($response->json('assets'))->firstWhere('id',$image->id);
  $this->assertCount(2,$asset['uses']);
  $this->assertSame('scene',$asset['uses'][0]['kind']);
  $this->assertSame('Another doorway',$asset['uses'][1]['name']);
  $this->assertStringContainsString('page='.$other->id,$asset['uses'][1]['url']);
  $this->assertSame([$p->id,$other->id],$asset['page_ids']);
 }
 public function test_asset_names_archiving_and_usage_links_are_owned_and_preserve_assignments(): void {
  [$u,$s,$p,$doc]=$this->setupScene();
  $a=$s->assets()->create(['name'=>'Original','path'=>'test.png','mime'=>'image/png','bytes'=>1]);
  $doc['visuals'][0]['asset_id']=$a->id;$doc['visuals'][1]['asset_id']=$a->id;$p->update(['visual_document'=>$doc]);
  $other=$s->pages()->create(['position'=>2,'title'=>'Next','visual_document'=>['visuals'=>[$doc['visuals'][0]]]]);
  $this->patchJson(route('assets.update',$a),['name'=>'Envelope artwork','archived'=>true])->assertOk();
  $response=$this->getJson(route('visuals.show',[$s,$p]))->assertOk()->assertJsonPath('assets.0.name','Envelope artwork')->assertJsonPath('assets.0.archived',true)->assertJsonCount(3,'assets.0.uses');
  $this->assertStringContainsString('tab=visuals',$response->json('assets.0.uses.0.url'));
  $this->assertEquals($a->id,$p->fresh()->visual_document['visuals'][0]['asset_id']);
  $this->assertSame('Envelope artwork',Asset::withGenerationNames(collect([$a->fresh()]),$s->id)->first()->name);
  $this->patchJson(route('assets.update',$a),['name'=>''])->assertUnprocessable();
  $this->patchJson(route('assets.update',$a),['archived'=>false])->assertOk()->assertJsonPath('archived',false);
  $this->actingAs(User::factory()->create())->patchJson(route('assets.update',$a),['name'=>'Not mine','archived'=>true])->assertNotFound();
  $this->assertSame('Envelope artwork',$a->fresh()->name);
 }
 public function test_inventory_rules_and_choices_validate_targets_and_round_trip(): void {
  [$u,$s,$p,$doc]=$this->setupScene();$object=$doc['visuals'][1]['id'];$scene=$doc['visuals'][0]['id'];
  $h=&$doc['visuals'][0]['hotspots'][0];$h['action']='inventory';$h['interaction_text']='A lock.';$h['fallback_text']='Nothing happens.';
  $h['inventory_rules']=[['object_id'=>$object,'response'=>'The envelope will not fit.','target_id'=>null,'consume'=>false]];
  $h['choices']=[['label'=>'Walk inside','response'=>'You enter.','target_id'=>$scene]];
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>1,'document'=>$doc])->assertOk();
  $this->getJson(route('visuals.show',[$s,$p]))->assertJsonPath('document.visuals.0.hotspots.0.inventory_rules.0.response','The envelope will not fit.');
  $h['inventory_rules'][0]['target_id']=$object;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>2,'document'=>$doc])->assertUnprocessable();
  $h['inventory_rules'][0]['target_id']=null;$h['inventory_rules'][0]['object_id']=$scene;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>2,'document'=>$doc])->assertUnprocessable();
  $h['inventory_rules'][0]['object_id']=$object;$h['inventory_rules'][]=$h['inventory_rules'][0];
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>2,'document'=>$doc])->assertUnprocessable();
  array_pop($h['inventory_rules']);$h['choices'][0]['target_id']=(string)Str::uuid();
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>2,'document'=>$doc])->assertUnprocessable();
  $h['choices'][0]['target_id']=$scene;$h['action']='choices';
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>2,'document'=>$doc])->assertOk();
 }
 public function test_retry_reuses_failed_snapshot_with_new_request_and_leaves_current_visual_untouched(): void {
  Queue::fake();[$u,$s,$p]=$this->setupScene();
  $this->postJson(route('images.generate',[$s,$p]),array_merge($this->payload($p),['name'=>'Original artwork']))->assertAccepted();
  $old=ImageGeneration::first();$stale=new GenerateSceneImage($old->id);$oldLedger=$old->llm_request_id;$old->update(['status'=>'failed','error'=>'Request expired.','started_at'=>now(),'usage'=>['old'=>true]]);
  $doc=$p->visual_document;$doc['visuals'][0]['prompt']='A completely different current prompt';$p->update(['visual_document'=>$doc,'visual_revision'=>2]);
  $key=(string)Str::uuid();
  $response=$this->postJson(route('images.retry',[$s,$p,$old]),['request_key'=>$key])->assertAccepted();
  $new=ImageGeneration::findOrFail($response->json('id'));
  $this->assertSame($old->id,$new->id);$this->assertSame($old->payload,$new->payload);$this->assertSame($old->references,$new->references);$this->assertSame('queued',$old->fresh()->status);
  $this->assertSame($old->name,$new->name);$this->assertNotSame($oldLedger,$new->llm_request_id);$this->assertNull($new->started_at);$this->assertNull($new->error);$this->assertNull($new->usage);$this->assertDatabaseCount('image_generations',1);
  Http::fake();$stale->handle(app(OpenRouter::class));$stale->failed(new \RuntimeException('Old timeout'));Http::assertNothingSent();$this->assertSame('queued',$new->fresh()->status);
  $this->assertSame($doc,$p->fresh()->visual_document);$this->assertSame(240,(new GenerateSceneImage($new->id))->timeout);
  $this->postJson(route('images.retry',[$s,$p,$old]),['request_key'=>$key])->assertUnprocessable();
  $this->postJson(route('images.retry',[$s,$p,$new]),['request_key'=>(string)Str::uuid()])->assertUnprocessable();
  $this->actingAs(User::factory()->create())->postJson(route('images.retry',[$s,$p,$old]),['request_key'=>(string)Str::uuid()])->assertNotFound();
  Queue::assertPushed(GenerateSceneImage::class,2);
 }
 public function test_storage_preflight_failure_never_submits_a_paid_call_and_releases_reservation(): void {
  Storage::fake('local');Queue::fake();[$u,$s,$p]=$this->setupScene();
  $u->forceFill(['openrouter_key'=>null])->save();$this->actingAs($u);
  $this->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertAccepted();
  $job=ImageGeneration::first();Http::fake();
  $this->mock(\App\Services\ImageStorage::class)->shouldReceive('prepare')->once()->andThrow(new \RuntimeException('Not writable'));
  (new GenerateSceneImage($job->id))->handle(app(OpenRouter::class));
  Http::assertNothingSent();$this->assertSame('failed',$job->fresh()->status);
  $this->assertStringContainsString('storage is not writable',$job->fresh()->error);
  $this->assertSame(0,$u->fresh()->llm_reserved);$this->assertSame(0,$u->fresh()->llm_spent);
 }
 public function test_storage_preflight_rejects_submission_without_queue_or_credit_reservation(): void {
  Queue::fake();[$u,$s,$p]=$this->setupScene();
  $this->mock(\App\Services\ImageStorage::class)->shouldReceive('prepare')->once()->andThrow(new \RuntimeException('Storage blocked'));
  $this->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertUnprocessable()->assertJsonValidationErrors('storage');
  Queue::assertNothingPushed();$this->assertDatabaseCount('image_generations',0);$this->assertDatabaseCount('llm_requests',0);
 }
 public function test_h3_image_sizes_and_defaults(): void {
  [$u,$s,$p]=$this->setupScene();
  config(['video.mode'=>'hub']);
  $url=route('images.generate',[$s,$p]);
  foreach([null,'1K','2K','4K'] as $resolution){
   $data=array_merge($this->payload($p),['model'=>'minimax_h3_image_t2i',
    'settings'=>array_filter(['resolution'=>$resolution,'aspect_ratio'=>'9:16','enhancer'=>'off'])]);
   $id=$this->postJson($url,$data)->assertAccepted()->json('id');
   $job=\App\Models\VideoGeneration::where('image_generation_id',$id)->sole();
   $this->assertSame($resolution??'2K',$job->parameters['resolution']);
   $this->assertSame('off',$job->parameters['enhancer']);
  }
  $data['settings']['resolution']='2 MP';
  $this->postJson($url,$data)->assertUnprocessable()->assertJsonValidationErrors('resolution');
 }
 public function test_h3_image_reference_limits(): void {
  [$u,$s,$p]=$this->setupScene();
  $url=route('images.generate',[$s,$p]);
  $data=array_merge($this->payload($p),['model'=>'minimax_h3_image_edit','settings'=>[]]);
  $this->postJson($url,$data)->assertUnprocessable();
  $data['references']=[1,2,3,4,5];
  $this->postJson($url,$data)->assertUnprocessable();
 }
 public function test_comfy_text_relay_downloads_one_verified_image(): void {
  Storage::fake('local');
  Queue::fake();
  // QueueFake never runs the job that releases SyncVideo's file lock.
  config(['cache.stores.file'=>['driver'=>'array']]);
  Cache::forgetDriver('file');
  [$u,$s,$p]=$this->setupScene();
  config(['video.mode'=>'relay','video.relay_token'=>'local','video.hub_url'=>'https://hub.example']);
  $data=array_merge($this->payload($p),['model'=>'ideogram_t2i','settings'=>['resolution'=>'4K','aspect_ratio'=>'9:16']]);
  $id=$this->postJson(route('images.generate',[$s,$p]),$data)->assertAccepted()->json('id');
  Queue::assertPushed(\App\Jobs\SyncVideo::class);
  Queue::assertNotPushed(GenerateSceneImage::class);
  $job=\App\Models\VideoGeneration::where('image_generation_id',$id)->firstOrFail();
  $file=\Illuminate\Http\UploadedFile::fake()->image('result.png');
  $bytes=file_get_contents($file->getRealPath());
  config(['video.cloudfront_url'=>'https://cdn.example/', 'video.bucket_folder'=>'/dev/render files/']);
  $url='https://hub.example/api/video/relay';
  $hash=hash('sha256',$bytes);
  $cdn='https://cdn.example/dev/render%20files/'.$hash.'.png';
  Http::fake([
   $url=>Http::response(['id'=>'remote-001']),
   $url.'/remote-001'=>Http::response(['status'=>'completed','progress'=>100,'output_sha256'=>$hash,'output_via_cloudfront'=>true]),
   $cdn=>Http::response($bytes),
  ]);
  $relay=app(\App\Services\VideoRelay::class);
  $relay->sync($job);
  $relay->sync($job);
  Http::assertSentCount(3);
  Http::assertSent(fn($request)=>$request->url()===$cdn && !$request->hasHeader('Authorization'));
  $this->assertTrue($job->fresh()->output_via_cloudfront);
  $this->assertSame('completed',ImageGeneration::find($id)->status);
  $this->assertSame($bytes,Storage::disk('local')->get($s->assets()->sole()->path));
 }
 public function test_comfy_edit_worker_and_text_validation(): void {
  Storage::fake('local');
  [$u,$s,$p]=$this->setupScene();
  $u->forceFill(['openrouter_key'=>null])->save();
  config(['story.openrouter_key'=>null,'video.mode'=>'hub']);
  $file=\Illuminate\Http\UploadedFile::fake()->image('source.png',3000,1500);
  Storage::disk('local')->put('source.png',file_get_contents($file->getRealPath()));
  $asset=$s->assets()->create(['name'=>'Source','path'=>'source.png','mime'=>'image/png','bytes'=>100,'role'=>'scene']);
  $data=array_merge($this->payload($p),['model'=>'moss_t2i','settings'=>['enhancer'=>'off'],'references'=>[$asset->id]]);
  $url=route('images.generate',[$s,$p]);
  $this->postJson($url,$data)->assertUnprocessable();
  $data['model']='moss_edit';
  $this->postJson($url,array_merge($data,['settings'=>['resolution'=>'4 MP']]))->assertUnprocessable();
  $image=$this->postJson($url,$data)->assertAccepted()->json('id');
  \DB::table('video_access_tokens')->insert(['role'=>'worker','name'=>'gpu','token_hash'=>hash('sha256','gpu')]);
  $headers=['Authorization'=>'Bearer gpu'];
  $claim=$this->postJson('/api/video/worker/claim',['worker_id'=>'gpu','engines'=>['moss_edit'=>1]],$headers)
    ->assertOk()->assertJsonPath('parameters.enhancer','off')->assertJsonPath('source_size',[2048,1024])->json();
  $headers['X-Video-Claim']=$claim['claim_key'];
  $base='/api/video/worker/'.$claim['id'];
  $this->postJson($base.'/heartbeat',['status'=>'running'],$headers)->assertOk();
  $this->assertSame('running',ImageGeneration::find($image)->status);
  $this->post($base.'/complete',['video'=>$file,'sha256'=>hash_file('sha256',$file->getRealPath())],$headers)->assertOk();
  $this->post($base.'/complete',[],$headers)->assertOk();
  $result=ImageGeneration::find($image);
  $this->assertSame('completed',$result->status);
  $this->assertSame(2,$s->assets()->count());
  Storage::disk('local')->assertExists(Asset::find($result->asset_ids[0])->path);
  $this->assertDatabaseCount('llm_requests',0);
 }
 private function payload($p): array {return ['revision'=>$p->visual_revision,'visual_id'=>$p->visual_document['visuals'][0]['id'],'request_key'=>(string)Str::uuid(),'model'=>'openai/image','references'=>[],'settings'=>['quality'=>'high']];}
 public function test_object_actions_save_reversible_links_and_reject_scene_targets(): void {
  [$u,$s,$p,$doc]=$this->setupScene();
  $doc['visuals'][0]['description']='A silent porch.';$doc['visuals'][1]['description']='A sealed envelope.';
  $closed=$doc['visuals'][1]['id'];$open=(string)Str::uuid();
  $doc['visuals'][1]['actions']=[['id'=>(string)Str::uuid(),'label'=>'Open','target_id'=>$open]];
  $doc['visuals'][]=['id'=>$open,'name'=>'Opened envelope','kind'=>'object','asset_id'=>null,'prompt'=>'Open envelope','hotspots'=>[],'actions'=>[['id'=>(string)Str::uuid(),'label'=>'Close','target_id'=>$closed]]];
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>1,'document'=>$doc])->assertOk();
  $this->getJson(route('visuals.show',[$s,$p]))->assertJsonPath('document.visuals.0.description','A silent porch.')->assertJsonPath('inventory_items.0.description','A sealed envelope.')->assertJsonPath('inventory_items.0.actions.0.target_id',$open)->assertJsonPath('inventory_items.1.actions.0.target_id',$closed);
  $doc['visuals'][1]['actions'][0]['target_id']=$doc['visuals'][0]['id'];
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>2,'document'=>$doc])->assertUnprocessable();
  $doc['visuals'][1]['actions'][0]['target_id']=(string)Str::uuid();
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>2,'document'=>$doc])->assertUnprocessable();
  $doc['visuals'][1]['actions'][0]['target_id']=null;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>2,'document'=>$doc])->assertOk();
 }
 public function test_catalog_requests_do_not_consume_generation_quota_and_generation_stays_limited(): void {
  Queue::fake();[$u,$s,$p]=$this->setupScene();
  for($i=0;$i<8;$i++) {
   $this->getJson(route('ai.models',['modality'=>'image']))->assertOk();
   $this->getJson(route('ai.image-endpoints',['model'=>'openai/image']))->assertOk();
  }
  for($i=0;$i<6;$i++) $this->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertAccepted();
  $this->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertStatus(429)->assertHeader('Retry-After');
  $this->getJson(route('ai.models',['modality'=>'image']))->assertOk();
  $this->assertSame(6,ImageGeneration::count());
  foreach(['openrouter.image-models','openrouter.image-endpoints.'.hash('sha256','openai/image')] as $key) Cache::put($key,Cache::get($key),120);
  $this->travel(61)->seconds();
  $this->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertAccepted();
 }
 public function test_generation_workspace_is_private_and_returns_original_prompt_snapshot(): void {
  Queue::fake();[$u,$s,$p]=$this->setupScene();
  $this->get(route('images.studio',[$s,$p]))->assertOk()->assertSee('Copy prompt')->assertDontSee('Current visual')->assertDontSee('selectGenerationVisual()')->assertDontSee('Include as reference')->assertSee('Character reference views')->assertDontSee('Edit this image');
  $this->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertAccepted();
  $doc=$p->visual_document;$doc['visuals'][0]['prompt']='Changed later';$p->update(['visual_document'=>$doc]);
  $this->getJson(route('visuals.show',[$s,$p]))->assertJsonPath('jobs.0.prompt','A porch without a note')->assertJsonPath('jobs.0.model','openai/image');
  $this->actingAs(User::factory()->create())->get(route('images.studio',[$s,$p]))->assertNotFound();
 }
 public function test_completed_generation_can_move_only_to_an_owned_page_visual(): void {
  Queue::fake();[$u,$s,$p,$doc]=$this->setupScene();
  $this->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertAccepted();
  $job=ImageGeneration::first();$job->update(['status'=>'completed']);$payload=$job->payload;
  $this->patchJson(route('images.move',[$s,$p,$job]),['visual_id'=>$doc['visuals'][1]['id'],'revision'=>1])->assertOk();
  $this->assertSame($doc['visuals'][1]['id'],$job->fresh()->visual_id);$this->assertSame($payload,$job->fresh()->payload);
  $this->assertSame($doc,$p->fresh()->visual_document);
  $this->patchJson(route('images.move',[$s,$p,$job]),['visual_id'=>(string)Str::uuid(),'revision'=>1])->assertUnprocessable();
  $this->patchJson(route('images.move',[$s,$p,$job]),['visual_id'=>$doc['visuals'][0]['id'],'revision'=>9])->assertUnprocessable();
  $job->update(['status'=>'running']);
  $this->patchJson(route('images.move',[$s,$p,$job]),['visual_id'=>$doc['visuals'][0]['id'],'revision'=>1])->assertUnprocessable();
  $this->actingAs(User::factory()->create())->patchJson(route('images.move',[$s,$p,$job]),['visual_id'=>$doc['visuals'][0]['id'],'revision'=>1])->assertNotFound();
 }
 public function test_image_picker_names_follow_moved_generations_including_older_moves(): void {
  Queue::fake();[$u,$s,$p,$doc]=$this->setupScene();
  $this->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertAccepted();
  $job=ImageGeneration::first();
  $asset=$s->assets()->create(['name'=>'Old scene name','path'=>'test.png','mime'=>'image/png','bytes'=>10,'role'=>'scene']);
  $job->update(['status'=>'completed','asset_ids'=>[$asset->id],'name'=>'Previously moved']);
  $this->getJson(route('visuals.show',[$s,$p]))->assertJsonPath('assets.0.name','Previously moved · render '.$job->id.'-1');
  $this->get(route('stories.edit',[$s,'page'=>$p->id]))->assertOk();
  $this->patchJson(route('images.move',[$s,$p,$job]),['visual_id'=>$doc['visuals'][1]['id'],'revision'=>1])->assertOk();
  $this->assertSame('Note · render '.$job->id.'-1',$asset->fresh()->name);
  $this->assertSame('object',$asset->fresh()->role);
  $this->getJson(route('visuals.show',[$s,$p]))->assertJsonPath('assets.0.name','Note · render '.$job->id.'-1')->assertJsonPath('jobs.0.name','Note');
 }
 public function test_unfinished_inspect_draft_saves_and_can_open_generation(): void {
  [$u,$s,$p,$doc]=$this->setupScene();$doc['visuals'][0]['hotspots'][0]['object_id']=null;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>1,'document'=>$doc])->assertOk();
  $this->get(route('images.studio',[$s,$p]))->assertOk();
  $this->assertNull($p->fresh()->visual_document['visuals'][0]['hotspots'][0]['object_id']);
 }
 public function test_visual_document_autosaves_and_rejects_conflicts_and_out_of_bounds(): void {
  [$u,$s,$p,$doc]=$this->setupScene();
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>1,'document'=>$doc])->assertOk()->assertJsonPath('revision',2);
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>1,'document'=>$doc])->assertUnprocessable()->assertJsonValidationErrors('revision');
  $doc['visuals'][0]['hotspots'][0]['x']=0.95;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>2,'document'=>$doc])->assertUnprocessable();
 }
 public function test_private_ownership_and_cross_story_asset_rejection(): void {
  [$u,$s,$p,$doc]=$this->setupScene();$other=Story::create(['user_id'=>$u->id,'title'=>'Other','premise'=>'Other']);
  $a=$other->assets()->create(['name'=>'Foreign','path'=>'other.png','mime'=>'image/png','bytes'=>1,'role'=>'scene']);
  $doc['visuals'][0]['asset_id']=$a->id;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>1,'document'=>$doc])->assertUnprocessable();
  $this->actingAs(User::factory()->create())->getJson(route('visuals.show',[$s,$p]))->assertNotFound();
  $this->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertNotFound();
 }
 public function test_invalid_hotspot_target_is_rejected(): void {
  [$u,$s,$p,$doc]=$this->setupScene();$doc['visuals'][0]['hotspots'][0]['object_id']=(string)Str::uuid();
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>1,'document'=>$doc])->assertUnprocessable();
 }
 public function test_generation_queues_once_without_changing_selected_images_or_text_credit(): void {
  Queue::fake();[$u,$s,$p]=$this->setupScene();$payload=$this->payload($p);
  $this->postJson(route('images.generate',[$s,$p]),$payload)->assertAccepted();
  $this->postJson(route('images.generate',[$s,$p]),$payload)->assertUnprocessable();
  Queue::assertPushed(GenerateSceneImage::class,1);
  $this->assertDatabaseCount('image_generations',1);$this->assertSame(0,$u->fresh()->llm_spent);
  $this->assertNull($p->fresh()->visual_document['visuals'][0]['asset_id']);
 }
 public function test_exhausted_credit_requires_personal_key_and_capabilities_are_validated(): void {
  Queue::fake();[$u,$s,$p]=$this->setupScene();$payload=$this->payload($p);$payload['settings']['quality']='unsupported';
  $this->postJson(route('images.generate',[$s,$p]),$payload)->assertUnprocessable();
  $u->forceFill(['openrouter_key'=>null,'llm_spent'=>5000000])->save();$this->actingAs($u);
  $this->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertUnprocessable()->assertJsonValidationErrors('key');
  Queue::assertNothingPushed();
 }
 public function test_worker_stores_version_and_never_submits_twice(): void {
  Storage::fake('local');Queue::fake();[$u,$s,$p]=$this->setupScene();
  $this->postJson(route('images.generate',[$s,$p]),array_merge($this->payload($p),['name'=>'Rainy Doorstep']))->assertAccepted();
  $job=ImageGeneration::first();
  $png='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aX5kAAAAASUVORK5CYII=';
  Http::fake(['*/images'=>Http::response(['data'=>[['b64_json'=>$png]],'usage'=>['cost'=>0]])]);
  (new GenerateSceneImage($job->id))->handle(app(OpenRouter::class));
  (new GenerateSceneImage($job->id))->handle(app(OpenRouter::class));
  Http::assertSentCount(1);$this->assertSame('completed',$job->fresh()->status);
  $asset=Asset::findOrFail($job->fresh()->asset_ids[0]);$this->assertSame('Rainy Doorstep',$asset->custom_name);Http::assertSent(fn($r)=>!isset($r['_asset_name']));Storage::disk('local')->assertExists($asset->path);
  $this->assertNull($p->fresh()->visual_document['visuals'][0]['asset_id']);
 }
 public function test_failed_provider_is_visible_and_not_retried(): void {
  Queue::fake();[$u,$s,$p]=$this->setupScene();$this->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertAccepted();
  $job=ImageGeneration::first();Http::fake(['*/images'=>Http::response(['error'=>'Failure'],500)]);
  (new GenerateSceneImage($job->id))->handle(app(OpenRouter::class));
  $this->assertSame('failed',$job->fresh()->status);$this->assertDatabaseCount('assets',0);Http::assertSentCount(1);
 }
 public function test_rejected_image_request_shows_redacted_reason_and_releases_reservation(): void {
  Queue::fake();[$u,$s,$p]=$this->setupScene();$u->forceFill(['openrouter_key'=>null])->save();$this->actingAs($u);
  $this->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertAccepted();
  $job=ImageGeneration::first();$payload=$job->payload;$payload['provider']=['require_parameters'=>true];$job->update(['payload'=>$payload]);
  Http::fake(['*/images'=>Http::response(['error'=>['message'=>'Unsupported field; key '.config('story.openrouter_key')]],400)]);
  (new GenerateSceneImage($job->id))->handle(app(OpenRouter::class));
  $this->assertStringContainsString('HTTP 400: Unsupported field',$job->fresh()->error);
  $this->assertStringNotContainsString(config('story.openrouter_key'),$job->fresh()->error);
  $this->assertSame(0,$u->fresh()->llm_reserved);
  Http::assertSent(fn($r)=>!isset($r['provider']));Http::assertSentCount(1);
 }
 public function test_reference_images_are_private_validated_and_sent_as_data_urls(): void {
  Storage::fake('local');Queue::fake();[$u,$s,$p]=$this->setupScene();
  $other=Story::create(['user_id'=>$u->id,'title'=>'Other','premise'=>'Other']);
  $foreign=$other->assets()->create(['name'=>'Foreign','path'=>'foreign.png','mime'=>'image/png','bytes'=>3,'role'=>'scene']);
  $payload=$this->payload($p);$payload['references']=[$foreign->id];
  $this->postJson(route('images.generate',[$s,$p]),$payload)->assertNotFound();
  $asset=$s->assets()->create(['name'=>'Reference','path'=>'reference.png','mime'=>'image/png','bytes'=>3,'role'=>'scene']);
  Storage::disk('local')->put('reference.png','abc');$payload['references']=[$asset->id];
  $this->postJson(route('images.generate',[$s,$p]),$payload)->assertAccepted();
  Http::fake(['*/images'=>Http::response(['data'=>[['b64_json'=>base64_encode('<svg/>')]]])]);
  $job=ImageGeneration::first();(new GenerateSceneImage($job->id))->handle(app(OpenRouter::class));
  Http::assertSent(fn($r)=>$r['input_references'][0]['image_url']['url']==='data:image/png;base64,YWJj' && !isset($r['provider']));
  $this->assertSame('failed',$job->fresh()->status);$this->assertCount(1,$s->assets()->get());
 }
 public function test_trial_images_share_chat_balance_and_settle_catalog_price_even_when_byok_cost_is_zero(): void {
  Storage::fake('local');Queue::fake();[$u,$s,$p]=$this->setupScene();
  $u->forceFill(['openrouter_key'=>null,'llm_spent'=>4900000])->save();$this->actingAs($u);
  $payload=$this->payload($p);$this->postJson(route('images.generate',[$s,$p]),$payload)->assertAccepted();
  $this->assertSame(52500,$u->fresh()->llm_reserved);
  $this->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertUnprocessable();
  $this->postJson(route('images.generate',[$s,$p]),$payload)->assertUnprocessable();
  $job=ImageGeneration::first();
  // Adding a personal key after enqueue must not change the captured funding.
  $u->forceFill(['openrouter_key'=>'added-later'])->save();
  $png='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aX5kAAAAASUVORK5CYII=';
  Http::fake(['*/images'=>Http::response(['data'=>[['b64_json'=>$png]],'usage'=>['cost'=>0]])]);
  (new GenerateSceneImage($job->id))->handle(app(OpenRouter::class));
  (new GenerateSceneImage($job->id))->handle(app(OpenRouter::class));
  $this->assertSame('completed',$job->fresh()->status);
  $this->assertSame(4950000,$u->fresh()->llm_spent);$this->assertSame(0,$u->fresh()->llm_reserved);
  Http::assertSentCount(1);Http::assertSent(fn($r)=>$r->hasHeader('Authorization','Bearer '.config('story.openrouter_key')));
 }
 public function test_unsubmitted_failure_releases_credit_but_provider_failure_retains_it(): void {
  Queue::fake();[$u,$s,$p]=$this->setupScene();$u->forceFill(['openrouter_key'=>null])->save();$this->actingAs($u);
  $this->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertAccepted();$job=ImageGeneration::first();
  Http::fake(['*/images'=>Http::response([],500)]);(new GenerateSceneImage($job->id))->handle(app(OpenRouter::class));
  $this->assertSame(52500,$u->fresh()->llm_reserved);$this->assertSame('uncertain',\App\Models\LlmRequest::find($job->llm_request_id)->status);
  $this->actingAs($u->fresh())->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertAccepted();$next=ImageGeneration::latest('id')->first();
  $p->delete();(new GenerateSceneImage($next->id))->handle(app(OpenRouter::class));
  $this->assertSame(52500,$u->fresh()->llm_reserved);Http::assertSentCount(1);
 }
 public function test_personal_job_never_falls_back_to_platform_after_key_removal(): void {
  Queue::fake();[$u,$s,$p]=$this->setupScene();$this->postJson(route('images.generate',[$s,$p]),$this->payload($p))->assertAccepted();
  $job=ImageGeneration::first();$u->forceFill(['openrouter_key'=>null])->save();Http::fake();
  (new GenerateSceneImage($job->id))->handle(app(OpenRouter::class));
  Http::assertNothingSent();$this->assertSame('failed',$job->fresh()->status);$this->assertSame(0,$u->fresh()->llm_spent);
 }
 public function test_independent_draft_saves_and_generates_in_place_once_without_changing_scenes(): void {
  Queue::fake();[$u,$s,$p,$doc]=$this->setupScene();
  $fields=['name'=>'Empty stone','prompt'=>'Open stone without key','video_prompt'=>'Slow push in','model'=>'openai/image','references'=>[],'settings'=>['quality'=>'high']];
  $id=$this->postJson(route('images.draft',[$s,$p]),$fields)->assertOk()->json('id');
  $this->assertDatabaseCount('llm_requests',0);Queue::assertNothingPushed();
  $this->postJson(route('images.draft',[$s,$p]),$fields+['draft_id'=>$id])->assertOk();$this->assertDatabaseCount('image_generations',1);
  $this->getJson(route('visuals.show',[$s,$p]))->assertJsonPath('jobs.0.status','draft')->assertJsonPath('jobs.0.video_prompt','Slow push in')->assertJsonPath('jobs.0.settings.quality','high');
  $payload=['draft_id'=>$id,'revision'=>$p->visual_revision,'request_key'=>(string)Str::uuid(),'model'=>'openai/image','references'=>[],'settings'=>['quality'=>'high'],'name'=>'Empty stone'];
  $this->postJson(route('images.generate',[$s,$p]),$payload)->assertAccepted()->assertJsonPath('id',$id);
  $this->assertDatabaseCount('image_generations',1);$this->assertSame($doc,$p->fresh()->visual_document);Queue::assertPushed(GenerateSceneImage::class,1);
  $this->postJson(route('images.generate',[$s,$p]),array_merge($payload,['request_key'=>(string)Str::uuid()]))->assertUnprocessable();
  $this->postJson(route('images.draft',[$s,$p]),$fields+['draft_id'=>$id])->assertUnprocessable();
  $new=$this->postJson(route('images.draft',[$s,$p]),$fields)->assertOk()->json('id');$this->assertNotSame($new,$id);
  $this->actingAs(User::factory()->create())->postJson(route('images.draft',[$s,$p]),$fields)->assertNotFound();
 }
 public function test_explicit_page_destinations_validate_ownership_and_migrate_old_links(): void {
  [$u,$s,$p,$doc]=$this->setupScene();$next=$s->pages()->create(['position'=>2,'title'=>'Hall','visual_document'=>$doc]);
  $doc['visuals'][0]['hotspots'][0]['action']='page';$doc['visuals'][0]['hotspots'][0]['target_page_id']=$next->id;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>1,'document'=>$doc])->assertOk();
  $other=Story::create(['user_id'=>$u->id,'title'=>'Other','premise'=>'Other']);$foreign=$other->pages()->create(['position'=>1,'title'=>'Foreign']);
  $doc['visuals'][0]['hotspots'][0]['target_page_id']=$foreign->id;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>2,'document'=>$doc])->assertUnprocessable();
  $doc['visuals'][0]['hotspots'][0]['action']='next_page';unset($doc['visuals'][0]['hotspots'][0]['target_page_id']);
  $p->refresh()->update(['visual_document'=>$doc]);$next->update(['visual_document'=>$doc]);
  (require database_path('migrations/2026_11_09_000002_explicit_page_destinations.php'))->up();
  $this->assertSame('page',$p->fresh()->visual_document['visuals'][0]['hotspots'][0]['action']);$this->assertSame($next->id,$p->fresh()->visual_document['visuals'][0]['hotspots'][0]['target_page_id']);
  $this->assertSame('complete',$next->fresh()->visual_document['visuals'][0]['hotspots'][0]['action']);
 }
 public function test_destination_scene_must_be_a_scene_on_selected_page(): void {
  [$u,$s,$p,$doc]=$this->setupScene();$sceneId=(string)Str::uuid();$objectId=(string)Str::uuid();
  $next=$s->pages()->create(['position'=>2,'title'=>'Hall','visual_document'=>['visuals'=>[['id'=>$sceneId,'kind'=>'scene','name'=>'Far corner','hotspots'=>[]],['id'=>$objectId,'kind'=>'object','name'=>'Key','hotspots'=>[]]]]]);
  $area=&$doc['visuals'][0]['hotspots'][0];$area['action']='page';$area['target_page_id']=$next->id;$area['target_scene_id']=$sceneId;
  $this->putJson(route('visuals.update',[$s,$p]),['revision'=>1,'document'=>$doc])->assertOk();
  $this->assertSame($sceneId,$p->fresh()->visual_document['visuals'][0]['hotspots'][0]['target_scene_id']);
  $area['target_scene_id']=$objectId;$this->putJson(route('visuals.update',[$s,$p]),['revision'=>2,'document'=>$doc])->assertUnprocessable();
  $area['target_scene_id']=$doc['visuals'][0]['id'];$this->putJson(route('visuals.update',[$s,$p]),['revision'=>2,'document'=>$doc])->assertUnprocessable();
  $area['target_page_id']=$p->id;$this->putJson(route('visuals.update',[$s,$p]),['revision'=>2,'document'=>$doc])->assertOk();
 }
}

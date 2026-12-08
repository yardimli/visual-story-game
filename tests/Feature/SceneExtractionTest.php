<?php
namespace Tests\Feature;
use App\Models\{User,Story,Asset,ImageGeneration,SceneExtraction};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Storage,Cache,Queue};
use Illuminate\Support\Str;
use Tests\TestCase;
class SceneExtractionTest extends TestCase {
 use RefreshDatabase;
 private function asset(Story $s,bool $alpha=false):Asset {
  $im=imagecreatetruecolor(100,100);imagealphablending($im,false);imagesavealpha($im,true);imagefill($im,0,0,imagecolorallocatealpha($im,120,80,40,$alpha?127:0));ob_start();imagepng($im);$bytes=ob_get_clean();imagedestroy($im);$path='test/'.Str::uuid().'.png';Storage::disk('local')->put($path,$bytes);return Asset::create(['story_id'=>$s->id,'name'=>'Image','path'=>$path,'mime'=>'image/png','bytes'=>strlen($bytes),'role'=>'scene']);
 }
 private function fixture():array {
  Storage::fake('local');Queue::fake();$u=User::factory()->create();$u->forceFill(['openrouter_key'=>'test-key'])->save();$this->actingAs($u);
  $s=Story::create(['user_id'=>$u->id,'title'=>'House','premise'=>'Test']);$a=$this->asset($s);$item=['id'=>(string)Str::uuid(),'name'=>'Key','description'=>'Brass','kind'=>'object','asset_id'=>null,'hotspots'=>[]];$s->update(['inventory_document'=>['visuals'=>[$item]]]);
  $area=['id'=>(string)Str::uuid(),'label'=>'Key','action'=>'pickup_v2','object_id'=>$item['id'],'target_id'=>null,'description'=>'','overlay'=>false,'x'=>.1,'y'=>.2,'width'=>.2,'height'=>.3];
  $v=['id'=>(string)Str::uuid(),'name'=>'Hall','kind'=>'scene','asset_id'=>$a->id,'hotspots'=>[$area]];
  $p=$s->pages()->create(['position'=>1,'title'=>'Hall','visual_document'=>['visuals'=>[$v]]]);$s->refresh();$p->refresh();
  $data=['visual_id'=>$v['id'],'revision'=>$p->visual_revision,'areas'=>[['id'=>$area['id'],'bounds'=>['x'=>.08,'y'=>.18,'width'=>.25,'height'=>.35]]]];
  Cache::put('openrouter.image-models',[['id'=>'openai/image','name'=>'Image','architecture'=>['output_modalities'=>['image']]]],60);
  Cache::put('openrouter.image-endpoints.'.hash('sha256','openai/image'),[['provider_name'=>'OpenAI','provider_tag'=>'openai','supported_parameters'=>['input_references'=>['max'=>4]],'pricing'=>[['billable'=>'output_image','unit'=>'image','cost_usd'=>.05]]]],60);
  return [$u,$s,$p,$data];
 }
 public function test_dialog_people_extract_and_activate_without_inventory_or_flags():void {
  [$u,$s,$p,$data]=$this->fixture();$doc=$p->visual_document;$doc['visuals'][0]['scene_type']='dialog';$doc['visuals'][0]['hotspots'][0]['object_id']=null;$p->update(['visual_document'=>$doc]);$data['mode']='characters';
  $inventory=$s->inventory_document;$flags=$s->game_flags;$inventoryRevision=$s->inventory_revision;
  $b=$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->json();
  $this->assertCount(2,$b['outputs']);$this->assertSame(['background','layer'],array_column($b['outputs'],'type'));$this->assertStringContainsString('person',$b['outputs'][1]['prompt']);
  $batch=SceneExtraction::findOrFail($b['id']);$outputs=$batch->outputs;foreach($outputs as &$output)$output['accepted_asset_id']=$this->asset($s,true)->id;unset($output);$batch->update(['outputs'=>$outputs]);
  $this->postJson(route('extractions.activate',[$s,$p,$batch]),['revision'=>$b['revision'],'inventory_revision'=>$b['inventory_revision']])->assertOk();
  $scene=$p->fresh()->visual_document['visuals'][0];$this->assertSame($outputs[0]['accepted_asset_id'],$scene['asset_id']);$this->assertSame($outputs[1]['accepted_asset_id'],$scene['hotspots'][0]['overlay_asset_id']);$this->assertSame($outputs[1]['bounds'],$scene['hotspots'][0]['overlay_bounds']);
  $s->refresh();$this->assertSame($inventory,$s->inventory_document);$this->assertSame($flags,$s->game_flags);$this->assertSame($inventoryRevision,$s->inventory_revision);
  $area=$scene['hotspots'][0];$override=['area_id'=>$area['id'],'asset_id'=>$outputs[1]['accepted_asset_id'],'x'=>.2,'y'=>.1,'width'=>.3,'height'=>.4];
  $scene['dialog_frames']=[['id'=>(string)Str::uuid(),'text'=>'Hello','scene_people'=>[$override]],['id'=>(string)Str::uuid(),'text'=>'Again','scene_people'=>[$override]]];
  $validated=app(\App\Services\SceneDocument::class)->validate($s,['visuals'=>[$scene]],$p->id);$this->assertSame($override,$validated['visuals'][0]['dialog_frames'][0]['scene_people'][0]);
 }
 public function test_dialog_people_reject_foreign_images_and_unknown_person_overrides():void {
  [$u,$s,$p,$data]=$this->fixture();$doc=$p->visual_document;$scene=&$doc['visuals'][0];$scene['scene_type']='dialog';
  $other=Story::create(['user_id'=>$u->id,'title'=>'Other','premise'=>'Other']);$foreign=$this->asset($other);
  $scene['dialog_frames']=[['id'=>(string)Str::uuid(),'text'=>'Hello','scene_people'=>[['area_id'=>$scene['hotspots'][0]['id'],'asset_id'=>$foreign->id,'x'=>0,'y'=>0,'width'=>.2,'height'=>.3]]]];
  try {app(\App\Services\SceneDocument::class)->validate($s,$doc,$p->id);$this->fail('Foreign image accepted');}catch(\Illuminate\Validation\ValidationException $e){$this->assertArrayHasKey('visuals.0.dialog_frames.0.scene_people.0.asset_id',$e->errors());}
  $scene['dialog_frames'][0]['scene_people'][0]['asset_id']=null;$scene['dialog_frames'][0]['scene_people'][0]['area_id']=(string)Str::uuid();
  $this->expectException(\Illuminate\Validation\ValidationException::class);app(\App\Services\SceneDocument::class)->validate($s,$doc,$p->id);
 }
 public function test_extracted_dialog_person_cannot_be_removed_until_plan_is_deleted():void {
  [$u,$s,$p,$data]=$this->fixture();$doc=$p->visual_document;$scene=&$doc['visuals'][0];$scene['scene_type']='dialog';
  $plan=SceneExtraction::create(['story_id'=>$s->id,'story_page_id'=>$p->id,'visual_id'=>$scene['id'],'source_asset_id'=>$scene['asset_id'],'mode'=>'characters','applied_at'=>now(),'outputs'=>[['id'=>(string)Str::uuid(),'type'=>'layer','area_id'=>$scene['hotspots'][0]['id'],'versions'=>[]]]]);
  $scene['hotspots']=[];
  try {app(\App\Services\SceneDocument::class)->validate($s,$doc,$p->id);$this->fail('Extracted person removed');}catch(\Illuminate\Validation\ValidationException $e){$this->assertStringContainsString('Delete the extraction plan',$e->getMessage());}
  $this->deleteJson(route('extractions.delete',[$s,$p,$plan]))->assertOk();
  $validated=app(\App\Services\SceneDocument::class)->validate($s,$doc,$p->id);$this->assertSame([],$validated['visuals'][0]['hotspots']);
 }
 public function test_incremental_update_preserves_existing_outputs_and_only_prepares_new_area():void {
  [$u,$s,$p,$data]=$this->fixture();
  $b=$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->json();
  $batch=SceneExtraction::findOrFail($b['id']);$outputs=$batch->outputs;
  foreach($outputs as &$o)$o['accepted_asset_id']=$this->asset($s,true)->id;unset($o);
  $batch->update(['outputs'=>$outputs]);$clean=$outputs[0]['accepted_asset_id'];
  $doc=$p->fresh()->visual_document;$area=$doc['visuals'][0]['hotspots'][0];$area['id']=(string)Str::uuid();$area['label']='Bag';$area['object_id']=null;$doc['visuals'][0]['hotspots'][]=$area;$p->update(['visual_document'=>$doc]);
  $data['update_plan_id']=$batch->id;$data['areas'][0]['id']=$area['id'];
  $updated=$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->json();
  $this->assertSame($batch->id,$updated['id']);$this->assertSame($clean,$updated['source_asset_id']);$this->assertCount(5,$updated['outputs']);
  $this->assertNull($updated['outputs'][0]['accepted_asset_id']);$this->assertStringContainsString('1. Bag',$updated['outputs'][0]['prompt']);$this->assertStringNotContainsString('1. Key',$updated['outputs'][0]['prompt']);
  foreach(array_slice($outputs,1) as $old){$kept=collect($updated['outputs'])->firstWhere('id',$old['id']);$this->assertSame($old['accepted_asset_id'],$kept['accepted_asset_id']);$this->assertSame($old['versions'],$kept['versions']);$this->assertTrue($kept['reused']);}
  $this->assertDatabaseCount('scene_extractions',1);$this->assertDatabaseCount('image_generations',0);
  $data['revision']=$updated['revision'];$this->postJson(route('extractions.store',[$s,$p]),$data)->assertUnprocessable();
 }
 public function test_background_uses_numbered_reference_with_optional_original():void {
  [$u,$s,$p,$data]=$this->fixture();$original=$s->assets()->first();$originalBytes=Storage::disk('local')->get($original->path);
  foreach(['original_and_annotated'=>2,'annotated_only'=>1] as $mode=>$count){
   $data['background_references']=$mode;
   $batch=$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->json();$output=$batch['outputs'][0];
   $this->assertCount($count,$output['references']);$this->assertSame($mode,$output['reference_mode']);
   if($count===2)$this->assertSame($original->id,$output['references'][0]);
   $annotated=Asset::findOrFail(end($output['references']));$bytes=Storage::disk('local')->get($annotated->path);
   $this->assertNotSame($originalBytes,$bytes);$this->assertSame([100,100],array_slice(getimagesizefromstring($bytes),0,2));
   $this->assertStringContainsString('1. Key',$output['prompt']);$this->assertStringNotContainsString('normalized rectangle',$output['prompt']);
   $this->assertStringContainsString($count===2?'Edit image 1':'Edit the supplied annotated',$output['prompt']);
   $this->assertCount(1,$batch['outputs'][1]['references']);
  }
  $this->assertSame($originalBytes,Storage::disk('local')->get($original->path));$this->assertDatabaseCount('image_generations',0);
 }
 public function test_empty_locations_reuse_background_and_inventory_and_generate_only_fitted_layers():void {
  [$u,$s,$p,$data]=$this->fixture();$inventory=$s->inventory_document;$itemAsset=$this->asset($s,true);$inventory['visuals'][0]['asset_id']=$itemAsset->id;$s->update(['inventory_document'=>$inventory]);
  $data['areas'][0]['initial_empty']=true;
  $b=$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->json();
  $this->assertSame($b['source_asset_id'],$b['outputs'][0]['accepted_asset_id']);$this->assertSame($itemAsset->id,$b['outputs'][2]['accepted_asset_id']);
  $this->assertCount(2,$b['outputs'][1]['references']);$this->assertSame($itemAsset->id,$b['outputs'][1]['references'][1]);$this->assertStringContainsString('empty location crop',$b['outputs'][1]['prompt']);
  $layer=$this->asset($s,true);$job=ImageGeneration::create(['user_id'=>$u->id,'story_id'=>$s->id,'story_page_id'=>$p->id,'visual_id'=>(string)Str::uuid(),'kind'=>'scene','name'=>'Placed item','request_key'=>(string)Str::uuid(),'status'=>'completed','asset_ids'=>[$layer->id],'payload'=>[],'references'=>[],'pricing'=>[]]);
  $batch=SceneExtraction::find($b['id']);$outputs=$batch->outputs;$outputs[1]['versions']=[$job->id];$batch->update(['outputs'=>$outputs]);$this->getJson(route('extractions.index',[$s,$p]))->assertOk();
  $this->postJson(route('extractions.activate',[$s,$p,$batch]),['revision'=>$b['revision'],'inventory_revision'=>$b['inventory_revision']])->assertOk();
  $h=$p->fresh()->visual_document['visuals'][0]['hotspots'][0];$this->assertTrue($h['initial_empty']);$this->assertTrue($h['inventory_rules'][0]['allowed']);$this->assertSame($layer->id,$h['overlay_asset_id']);
  $this->assertTrue(collect($s->fresh()->game_flags)->firstWhere('key',$h['collectible_flag'])['initial']);$this->assertSame($itemAsset->id,$s->fresh()->inventory_document['visuals'][0]['asset_id']);
 }
 public function test_empty_location_requires_existing_inventory_artwork():void {
  [$u,$s,$p,$data]=$this->fixture();$data['areas'][0]['initial_empty']=true;
  $this->postJson(route('extractions.store',[$s,$p]),$data)->assertUnprocessable();$this->assertDatabaseCount('scene_extractions',0);
 }
 public function test_saved_plan_reference_mode_can_change_without_generating_or_losing_versions():void {
  [$u,$s,$p,$data]=$this->fixture();$data['background_references']='annotated_only';
  $b=$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->json();$o=$b['outputs'][0];$url=route('extractions.output',[$s,$p,$b['id'],$o['id']]);
  $this->postJson($url,['action'=>'unaccept'])->assertOk();
  $changed=$this->postJson($url,['action'=>'references','reference_mode'=>'original_and_annotated','prompt'=>$o['prompt'].' Keep the wallpaper.'])->assertOk()->json('outputs.0');
  $this->assertCount(2,$changed['references']);$this->assertSame($b['source_asset_id'],$changed['references'][0]);$this->assertNotSame($o['references'][0],$changed['references'][1]);
  $this->assertStringStartsWith('Edit image 1',$changed['prompt']);$this->assertStringContainsString('Keep the wallpaper.',$changed['prompt']);$this->assertStringNotContainsString('Edit the supplied annotated',$changed['prompt']);$this->assertSame($o['versions'],$changed['versions']);$this->assertNull($changed['accepted_asset_id']);
  $single=$this->postJson($url,['action'=>'references','reference_mode'=>'annotated_only'])->assertOk()->json('outputs.0');$this->assertCount(1,$single['references']);$this->assertStringStartsWith('Edit the supplied annotated',$single['prompt']);
  $this->postJson(route('extractions.output',[$s,$p,$b['id'],$b['outputs'][1]['id']]),['action'=>'references','reference_mode'=>'annotated_only'])->assertUnprocessable();
  $this->assertDatabaseCount('image_generations',0);$this->assertDatabaseCount('llm_requests',0);
 }
 public function test_missing_items_are_created_linked_and_reused_on_later_plans():void {
  [$u,$s,$p,$data]=$this->fixture();$doc=$p->visual_document;$missing=$doc['visuals'][0]['hotspots'][0];$missing['id']=(string)Str::uuid();$missing['label']='Fedora';$missing['description']='A felt hat';$missing['object_id']=null;$doc['visuals'][0]['hotspots'][]=$missing;$p->update(['visual_document'=>$doc]);
  $data['areas'][]=['id'=>$missing['id'],'bounds'=>['x'=>.5,'y'=>.5,'width'=>.2,'height'=>.2]];
  $result=$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->assertJsonCount(5,'outputs')->json();
  $items=$s->fresh()->inventory_document['visuals'];$this->assertCount(2,$items);$this->assertSame('Fedora',$items[1]['name']);$this->assertSame('A felt hat',$items[1]['description']);$this->assertNull($items[1]['asset_id']);
  $this->assertSame($items[1]['id'],$p->fresh()->visual_document['visuals'][0]['hotspots'][1]['object_id']);$this->assertSame($items[0]['id'],$p->fresh()->visual_document['visuals'][0]['hotspots'][0]['object_id']);$this->assertSame($p->visual_revision+1,$result['revision']);
  $data['revision']=$result['revision'];$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated();$this->assertCount(2,$s->fresh()->inventory_document['visuals']);$this->assertDatabaseCount('image_generations',0);
 }
 public function test_invalid_plan_does_not_leave_created_inventory_items_or_links():void {
  [$u,$s,$p,$data]=$this->fixture();$doc=$p->visual_document;$doc['visuals'][0]['hotspots'][0]['object_id']=null;$p->update(['visual_document'=>$doc]);$before=$s->inventory_document;$data['areas'][0]['bounds']['x']=.99;
  $this->postJson(route('extractions.store',[$s,$p]),$data)->assertUnprocessable();$this->assertSame($before,$s->fresh()->inventory_document);$this->assertNull($p->fresh()->visual_document['visuals'][0]['hotspots'][0]['object_id']);
 }
 public function test_legacy_inventory_without_description_can_be_extracted():void {
  [$u,$s,$p,$data]=$this->fixture();$inventory=$s->inventory_document;unset($inventory['visuals'][0]['description']);$s->update(['inventory_document'=>$inventory]);
  $this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->assertJsonCount(3,'outputs');
  $this->assertCount(1,$s->fresh()->inventory_document['visuals']);$this->assertDatabaseCount('image_generations',0);
 }
 public function test_switches_use_two_local_patches_without_inventory_or_scene_replacement():void {
  [$u,$s,$p,$data]=$this->fixture();$doc=$p->visual_document;$doc['visuals'][0]['hotspots'][0]['action']='state_v2';$doc['visuals'][0]['hotspots'][0]['object_id']=null;$doc['visuals'][0]['hotspots'][0]['state_prompt']='Button pressed inward';$doc['visuals'][0]['hotspots'][0]['state_description']='The button is pressed.';$p->update(['visual_document'=>$doc]);$data['mode']='switches';$beforeInventory=$s->inventory_document;
  $b=$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->assertJsonCount(2,'outputs')->json();$this->assertSame('switches',$b['mode']);$this->assertSame('switch_off',$b['outputs'][0]['type']);$this->assertNotNull($b['outputs'][0]['accepted_asset_id']);$this->assertSame($beforeInventory,$s->fresh()->inventory_document);
  $this->assertSame(['state_prompt'=>'Button pressed inward','state_description'=>'The button is pressed.'],$b['outputs'][1]['source_instructions']);
  $o=$b['outputs'][1];$asset=$this->asset($s);$job=ImageGeneration::create(['user_id'=>$u->id,'story_id'=>$s->id,'story_page_id'=>$p->id,'visual_id'=>(string)Str::uuid(),'kind'=>'scene','name'=>'Pressed','request_key'=>(string)Str::uuid(),'status'=>'completed','asset_ids'=>[$asset->id],'payload'=>[],'references'=>[],'pricing'=>[]]);
  $batch=SceneExtraction::find($b['id']);$outputs=$batch->outputs;$outputs[1]['versions']=[$job->id];$batch->update(['outputs'=>$outputs]);
  $this->postJson(route('extractions.output',[$s,$p,$batch,$o['id']]),['action'=>'accept','asset_id'=>$asset->id])->assertOk();
  $this->assertSame(0,$s->messages()->count());
  $this->postJson(route('extractions.activate',[$s,$p,$batch]),['revision'=>$p->visual_revision,'inventory_revision'=>$s->inventory_revision])->assertOk();
  $this->assertSame(1,$s->messages()->count());$this->assertStringContainsString('Switches applied',$s->messages()->first()->content);
  $visual=$p->fresh()->visual_document['visuals'][0];$h=$visual['hotspots'][0];$this->assertSame($doc['visuals'][0]['asset_id'],$visual['asset_id']);$this->assertSame($asset->id,$h['state_asset_id']);$this->assertSame('The button is pressed.',$h['state_description']);$this->assertNull($h['object_id']);$this->assertSame($beforeInventory,$s->fresh()->inventory_document);$this->assertSame($s->inventory_revision,$s->fresh()->inventory_revision);$this->assertNotEmpty($h['state_flag']);
 }
 public function test_legacy_pickup_is_not_eligible_for_v2_extraction():void {
  [$u,$s,$p,$data]=$this->fixture();$doc=$p->visual_document;$doc['visuals'][0]['hotspots'][0]['action']='pickup';$p->update(['visual_document'=>$doc]);
  $this->postJson(route('extractions.store',[$s,$p]),$data)->assertUnprocessable();$this->assertSame($doc,$p->fresh()->visual_document);
 }
 public function test_preparation_is_free_and_activation_requires_reviewed_outputs():void {
  [$u,$s,$p,$data]=$this->fixture();$original=$p->visual_document;
  $batch=$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->assertJsonCount(3,'outputs')->json();
  $this->assertDatabaseCount('image_generations',0);$this->assertDatabaseCount('llm_requests',0);$this->assertSame($original,$p->fresh()->visual_document);
  $this->postJson(route('extractions.activate',[$s,$p,$batch['id']]),['revision'=>$p->visual_revision,'inventory_revision'=>$s->inventory_revision])->assertUnprocessable();
  foreach($batch['outputs'] as $o){
   $a=$this->asset($s,$o['type']==='layer');$j=ImageGeneration::create(['user_id'=>$u->id,'story_id'=>$s->id,'story_page_id'=>$p->id,'visual_id'=>(string)Str::uuid(),'kind'=>'scene','name'=>'Result','request_key'=>(string)Str::uuid(),'status'=>'completed','asset_ids'=>[$a->id],'payload'=>[],'references'=>[],'pricing'=>[]]);
   $b=SceneExtraction::find($batch['id']);$outputs=$b->outputs;foreach($outputs as &$row)if($row['id']===$o['id'])$row['versions'][]=$j->id;unset($row);$b->update(['outputs'=>$outputs]);
   $this->postJson(route('extractions.output',[$s,$p,$b,$o['id']]),['action'=>'accept','asset_id'=>$a->id])->assertOk();
  }
  $this->assertSame(0,$s->messages()->count());
  $this->postJson(route('extractions.activate',[$s,$p,$batch['id']]),['revision'=>$p->visual_revision,'inventory_revision'=>$s->inventory_revision])->assertOk();
  $this->assertSame(1,$s->messages()->count());$this->assertStringContainsString('Key: removable scene layer',$s->messages()->first()->content);
  $h=$p->fresh()->visual_document['visuals'][0]['hotspots'][0];$this->assertTrue($h['overlay']);$this->assertSame(.08,$h['overlay_bounds']['x']);$this->assertSame(.1,$h['default_bounds']['x']);$this->assertSame(.08,$h['default_overlay_bounds']['x']);$this->assertSame(.1,$h['x']);$this->assertNull($h['target_id']);$this->assertSame([],$h['flag_conditions']);$this->assertTrue($h['placement_enabled']);$this->assertNotEmpty($h['collectible_flag']);$this->assertTrue($h['flag_effects'][0]['value']);$this->assertNotNull($s->fresh()->inventory_document['visuals'][0]['asset_id']);
  $this->assertSame($original['visuals'][0]['asset_id'],SceneExtraction::find($batch['id'])->source_asset_id);
  $this->postJson(route('extractions.activate',[$s,$p,$batch['id']]),['revision'=>$p->visual_revision,'inventory_revision'=>$s->inventory_revision])->assertUnprocessable();
 }
 public function test_versions_are_independent_and_active_output_is_not_submitted_twice():void {
  [$u,$s,$p,$data]=$this->fixture();$b=$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->json();$o=$b['outputs'][0];$url=route('extractions.output',[$s,$p,$b['id'],$o['id']]);
  $this->postJson($url,['action'=>'quote','model'=>'openai/image'])->assertUnprocessable();$this->assertDatabaseCount('image_generations',0);
  $this->postJson($url,['action'=>'generate','model'=>'openai/image'])->assertOk();$this->assertDatabaseCount('image_generations',1);
  $this->postJson($url,['action'=>'generate','model'=>'openai/image'])->assertUnprocessable();
  $job=ImageGeneration::first();$job->update(['status'=>'failed']);
  $this->postJson($url,['action'=>'generate','model'=>'openai/image','prompt'=>'Improved background'])->assertOk();
  $outputs=SceneExtraction::find($b['id'])->outputs;$this->assertCount(2,$outputs[0]['versions']);$this->assertCount(0,$outputs[1]['versions']);$this->assertNull($outputs[0]['accepted_asset_id']);
  $this->actingAs(User::factory()->create())->getJson(route('extractions.index',[$s,$p]))->assertNotFound();
  $this->postJson($url,['action'=>'generate','model'=>'openai/image'])->assertNotFound();
 }
 public function test_completed_layers_auto_accept_and_unaccept_persists_until_a_new_render_completes():void {
  [$u,$s,$p,$data]=$this->fixture();$b=$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->json();$o=$b['outputs'][1];$asset=$this->asset($s);
  $job=ImageGeneration::create(['user_id'=>$u->id,'story_id'=>$s->id,'story_page_id'=>$p->id,'visual_id'=>(string)Str::uuid(),'kind'=>'scene','name'=>'Opaque layer','request_key'=>(string)Str::uuid(),'status'=>'completed','asset_ids'=>[$asset->id],'payload'=>[],'references'=>[],'pricing'=>[]]);
  $batch=SceneExtraction::find($b['id']);$outputs=$batch->outputs;$outputs[1]['versions']=[$job->id];$batch->update(['outputs'=>$outputs]);$url=route('extractions.output',[$s,$p,$batch,$o['id']]);
  $this->getJson(route('extractions.index',[$s,$p]))->assertOk();$this->assertSame($asset->id,$batch->fresh()->outputs[1]['accepted_asset_id']);
  $this->postJson($url,['action'=>'unaccept'])->assertOk();
  $this->getJson(route('extractions.index',[$s,$p]))->assertOk();$this->assertNull($batch->fresh()->outputs[1]['accepted_asset_id']);
  $this->assertSame($p->visual_document,$p->fresh()->visual_document);
  $new=$job->replicate();$new->request_key=(string)Str::uuid();$new->status='running';$new->asset_ids=[];$new->save();
  $outputs=$batch->fresh()->outputs;$outputs[1]['versions'][]=$new->id;$batch->update(['outputs'=>$outputs]);
  $this->getJson(route('extractions.index',[$s,$p]))->assertOk();$this->assertNull($batch->fresh()->outputs[1]['accepted_asset_id']);
  $replacement=$this->asset($s,true);$new->update(['status'=>'completed','asset_ids'=>[$replacement->id]]);
  $this->getJson(route('extractions.index',[$s,$p]))->assertOk();$this->assertSame($replacement->id,$batch->fresh()->outputs[1]['accepted_asset_id']);
  $this->postJson($url,['action'=>'accept','asset_id'=>$asset->id])->assertOk();
  $this->getJson(route('extractions.index',[$s,$p]))->assertOk();$this->assertSame($asset->id,$batch->fresh()->outputs[1]['accepted_asset_id']);
  $bounds=['x'=>.2,'y'=>.2,'width'=>.3,'height'=>.3];$this->postJson($url,['action'=>'align','bounds'=>$bounds])->assertOk();$this->assertSame($bounds,$batch->fresh()->outputs[1]['bounds']);$this->assertSame(.1,$p->fresh()->visual_document['visuals'][0]['hotspots'][0]['x']);
 }
 public function test_invalid_rectangles_and_foreign_acceptance_are_rejected():void {
  [$u,$s,$p,$data]=$this->fixture();$invalid=$data;$invalid['areas'][0]['bounds']['x']=.9;$this->postJson(route('extractions.store',[$s,$p]),$invalid)->assertUnprocessable();$this->assertDatabaseCount('scene_extractions',0);
  $b=$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->json();
  $this->postJson(route('extractions.output',[$s,$p,$b['id'],$b['outputs'][1]['id']]),['action'=>'accept','asset_id'=>$b['source_asset_id']])->assertUnprocessable();
 }

 public function test_switch_references_preserve_crop_validate_ownership_and_can_be_cleared():void {
  [$u,$s,$p,$data]=$this->fixture();$doc=$p->visual_document;$doc['visuals'][0]['hotspots'][0]['action']='state_v2';$p->update(['visual_document'=>$doc]);$data['mode']='switches';
  $b=$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->json();$o=$b['outputs'][1];$extra=$this->asset($s);$url=route('extractions.output',[$s,$p,$b['id'],$o['id']]);
  $this->postJson($url,['action'=>'switch_references','extra_references'=>[$extra->id],'prompt'=>'Use image 2 for the new shape.'])->assertOk()->assertJsonPath('outputs.1.references',[$o['references'][0],$extra->id]);
  $this->assertDatabaseCount('image_generations',0);
  $foreign=Story::create(['user_id'=>$u->id,'title'=>'Other','premise'=>'Test']);$other=$this->asset($foreign);
  $this->postJson($url,['action'=>'switch_references','extra_references'=>[$other->id]])->assertUnprocessable();
  $this->postJson($url,['action'=>'switch_references','extra_references'=>[]])->assertOk()->assertJsonPath('outputs.1.references',[$o['references'][0]]);
 }

 public function test_padding_expands_switch_and_collectible_crops_without_expanding_click_targets():void {
  foreach(['switches','collectibles'] as $mode){
   [$u,$s,$p,$data]=$this->fixture();$doc=$p->visual_document;$doc['visuals'][0]['hotspots'][0]['action']=$mode==='switches'?'state_v2':'pickup_v2';$p->update(['visual_document'=>$doc]);$original=$doc['visuals'][0]['hotspots'][0];
   $data['mode']=$mode;$data['areas'][0]['padding']=['top'=>500,'right'=>10,'bottom'=>5,'left'=>5];$data['areas'][0]['equal_padding']=false;
   $b=$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->json();$type=$mode==='switches'?'switch_on':'layer';$layer=collect($b['outputs'])->firstWhere('type',$type);
   $this->assertEquals(.05,$layer['bounds']['x']);$this->assertEquals(0,$layer['bounds']['y']);$this->assertGreaterThan($original['width'],$layer['bounds']['width']);$this->assertEquals(.2,$layer['area_bounds']['width']);$this->assertSame(500,$layer['padding']['top']);
   $batch=SceneExtraction::find($b['id']);$outputs=$batch->outputs;foreach($outputs as &$o)$o['accepted_asset_id']=$this->asset($s,true)->id;unset($o);$batch->update(['outputs'=>$outputs]);
   $this->postJson(route('extractions.activate',[$s,$p,$batch]),['revision'=>$b['revision'],'inventory_revision'=>$b['inventory_revision']])->assertOk();$h=$p->fresh()->visual_document['visuals'][0]['hotspots'][0];
   foreach(['x','y','width','height'] as $key)$this->assertEquals($original[$key],$h[$key]);$this->assertEquals($layer['bounds'],$h['overlay_bounds']);
   $data['revision']=$p->fresh()->visual_revision;$data['areas'][0]['padding']['top']=501;$this->postJson(route('extractions.store',[$s,$p]),$data)->assertUnprocessable();
  }
 }

 public function test_plan_deletion_is_owned_and_keeps_images_and_scene():void {
  [$u,$s,$p,$data]=$this->fixture();$b=$this->postJson(route('extractions.store',[$s,$p]),$data)->assertCreated()->json();$doc=$p->fresh()->visual_document;$count=Asset::count();$url=route('extractions.delete',[$s,$p,$b['id']]);
  $this->actingAs(User::factory()->create())->deleteJson($url)->assertNotFound();$this->assertDatabaseHas('scene_extractions',['id'=>$b['id']]);
  $this->actingAs($u)->deleteJson($url)->assertOk();$this->assertDatabaseMissing('scene_extractions',['id'=>$b['id']]);$this->assertSame($count,Asset::count());$this->assertSame($doc,$p->fresh()->visual_document);
 }
 public function test_plan_name_can_be_updated_without_changing_outputs():void {
  [$u,$s,$p,$data]=$this->fixture();$plan=app(\App\Services\SceneExtractionService::class)->prepare($s,$p,$data);$outputs=$plan->outputs;
  $this->patchJson(route('extractions.rename',[$s,$p,$plan]),['name'=>'Hall collectibles'])->assertOk();$this->assertSame('Hall collectibles',$plan->fresh()->name);$this->assertSame($outputs,$plan->fresh()->outputs);
  $this->patchJson(route('extractions.rename',[$s,$p,$plan]),['name'=>''])->assertUnprocessable();
  $this->actingAs(User::factory()->create())->patchJson(route('extractions.rename',[$s,$p,$plan]),['name'=>'Wrong owner'])->assertNotFound();
 }
}

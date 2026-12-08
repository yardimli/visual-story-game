<?php
namespace Tests\Feature;

use App\Models\{Story, User, StoryCharacter};
use App\Services\{CompanionChanges, CompanionEditorActions};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CompanionAuthoringTest extends TestCase
{
    use RefreshDatabase;
    private Story $story;
    private $page;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create(); $this->actingAs($user);
        $this->story = Story::create(['user_id'=>$user->id,'title'=>'House','premise'=>'Explore']);
        $this->page = $this->story->pages()->create(['position'=>1,'title'=>'Room','visual_document'=>['visuals'=>[]]]);
    }

    private function proposal(array $changes)
    {
        $this->story->refresh();
        $proposal = ['changes'=>$changes];
        $proposal['_review'] = app(CompanionChanges::class)->prepare($this->story,$proposal);
        return $this->story->messages()->create(['role'=>'assistant','content'=>'Review these changes','revision'=>$this->story->revision,'proposal'=>$proposal]);
    }

    private function apply($message, array $selected = [0])
    {
        return $this->postJson(route('companion.changes',[$this->story,$message]),['selected'=>$selected]);
    }

    public function test_character_creation_is_reviewed_then_saves_profile_and_views(): void
    {
        $asset=$this->story->assets()->create(['name'=>'Visitor','path'=>'visitor.png','mime'=>'image/png','bytes'=>1,'role'=>'scene']);
        $message=$this->proposal([['scope'=>'create_character','fields'=>['name'=>'The Visitor','description'=>'Brown coat','views'=>[['label'=>'Rear','asset_id'=>$asset->id]]]]]);
        $this->assertDatabaseCount('story_characters',0);
        $this->apply($message)->assertOk();
        $character=StoryCharacter::firstOrFail();
        $this->assertSame($asset->id,$character->views[0]['asset_id']);
        $this->assertSame('character',$asset->fresh()->role);
        $edit=$this->proposal([['scope'=>'character','character_id'=>$character->id,'fields'=>['description'=>'Brown coat and red scarf']]]);
        $this->apply($edit)->assertOk();
        $this->assertSame('The Visitor',$character->fresh()->name);
        $this->assertCount(1,$character->fresh()->views);
        $stale=$this->proposal([['scope'=>'character','character_id'=>$character->id,'fields'=>['name'=>'Visitor']]]);
        $character->refresh()->increment('revision');
        $this->apply($stale)->assertUnprocessable();
    }

    public function test_new_scene_and_new_flag_can_be_applied_as_one_review(): void
    {
        $message=$this->proposal([
            ['scope'=>'story','fields'=>['game_flags'=>[['key'=>'door_open','label'=>'Door open','initial'=>false]]]],
            ['scope'=>'create_visual','page_id'=>$this->page->id,'fields'=>['name'=>'Porch','kind'=>'scene','hotspots'=>[
                ['label'=>'Door','description'=>'Pull the handle','action'=>'examine','x'=>.1,'y'=>.1,'width'=>.2,'height'=>.3,'flag_effects'=>[['key'=>'door_open','value'=>true]],'click_behavior'=>'text','action_preset'=>'custom_single','action_label'=>'Pull']
            ]]],
        ]);
        $this->apply($message,[1])->assertUnprocessable(); // Cannot apply dependent event without its flag.
        $this->assertSame([],$this->page->fresh()->visual_document['visuals']);
        $this->apply($message,[0,1])->assertOk();
        $area=$this->page->fresh()->visual_document['visuals'][0]['hotspots'][0];
        $this->assertSame('Pull',$area['action_label']);
        $this->assertSame('door_open-001',$area['flag_effects'][0]['key']);
    }

    public function test_editor_bridge_uses_manual_scene_validation_and_rejects_replay(): void
    {
        $visual=['id'=>(string)Str::uuid(),'name'=>'Hall','kind'=>'scene','asset_id'=>null,'hotspots'=>[]];
        $message=$this->proposal([['scope'=>'editor_action','fields'=>['operation'=>'scene.save','targets'=>['page'=>$this->page->id],'input'=>['document'=>['visuals'=>[$visual]]]]]]);
        $this->apply($message)->assertOk();
        $this->assertSame('Hall',$this->page->fresh()->visual_document['visuals'][0]['name']);
        $this->apply($message)->assertUnprocessable();
        try {
            $this->proposal([['scope'=>'editor_action','fields'=>['operation'=>'scene.save','targets'=>['page'=>$this->page->id],'input'=>['document'=>['visuals'=>[['name'=>'Missing identity']]]]]]]);
            $this->fail('Expected invalid document rejection');
        } catch (\Illuminate\Validation\ValidationException $e) {$this->assertNotEmpty($e->errors());}
        $this->assertSame('Hall',$this->page->fresh()->visual_document['visuals'][0]['name']);
    }

    public function test_editor_bridge_rejects_foreign_targets_and_unlisted_commands(): void
    {
        $other=Story::create(['user_id'=>$this->story->user_id,'title'=>'Other','premise'=>'Other']);
        $page=$other->pages()->create(['position'=>1,'title'=>'Other']);
        foreach ([['operation'=>'scene.save','targets'=>['page'=>$page->id],'input'=>[]],['operation'=>'account.delete','targets'=>[],'input'=>[]]] as $fields) {
            try {app(CompanionEditorActions::class)->prepare($this->story,$fields);$this->fail('Expected rejection');}
            catch (\Illuminate\Validation\ValidationException $e) {$this->assertNotEmpty($e->errors());}
        }
    }

    public function test_stale_manual_target_is_not_overwritten(): void
    {
        $message=$this->proposal([['scope'=>'editor_action','fields'=>['operation'=>'scene.save','targets'=>['page'=>$this->page->id],'input'=>['document'=>['visuals'=>[]]]]]]);
        $this->page->increment('visual_revision');
        $this->apply($message)->assertUnprocessable();
    }

    public function test_reference_video_command_saves_draft_without_starting_generation(): void
    {
        $asset=$this->story->assets()->create(['name'=>'Room','path'=>'room.png','mime'=>'image/png','bytes'=>1,'role'=>'scene']);
        $message=$this->proposal([['scope'=>'video','fields'=>['name'=>'Approach chest','prompt'=>'The person in <Picture 1> approaches the chest.','engine'=>'minimax_h3_reference','parameters'=>[],'first_asset_id'=>$asset->id,'reference_asset_ids'=>[$asset->id]]]]);
        $this->apply($message)->assertOk();
        $this->assertDatabaseHas('video_generations',['story_id'=>$this->story->id,'status'=>'draft','engine'=>'minimax_h3_reference']);
    }

    public function test_multiple_character_views_attach_to_sets_in_one_review_without_rendering(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $characters=[];
        foreach(['Ingrid','Oyvind'] as $name)$characters[]=app(\App\Services\CharacterSets::class)->save($this->story,['revision'=>0,'name'=>$name,'description'=>'Canonical face','sets'=>[['id'=>'default','name'=>'Default','modifier'=>'Original clothing','views'=>app(\App\Services\CharacterSets::class)->presets()]]]);
        $commands=[];
        foreach([$characters[0],$characters[1],$characters[0]] as $i=>$character)$commands[]=['scope'=>'editor_action','fields'=>['operation'=>'character.view','targets'=>['character'=>$character->id],'input'=>['page_id'=>$this->page->id,'label'=>$i===2?'Three-quarter portrait':'Front portrait','set_id'=>'default','prompt'=>'Focus on the face, soft lighting']]];
        $message=$this->proposal($commands);
        $this->assertSame([0,1,2],array_column($message->proposal['_review']['items'],'id'));
        $this->assertDatabaseCount('image_generations',0);
        $this->apply($message,[0,1,2])->assertOk();
        $this->assertDatabaseCount('image_generations',3);
        foreach($characters as $character){
            $view=collect($character->fresh()->sets[0]['views'])->firstWhere('key','portrait_front');
            $image=\App\Models\ImageGeneration::findOrFail($view['image_id']);
            $this->assertSame('draft',$image->status);
            $this->assertStringContainsString('Focus on the face',$image->payload['prompt']);
        }
        $this->assertNotEmpty(collect($characters[0]->fresh()->sets[0]['views'])->firstWhere('key','portrait_three_quarter')['image_id']);
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
    }

    public function test_character_view_batch_rejects_stale_review_before_writing_and_supports_subset(): void
    {
        $characters=[];$commands=[];
        foreach(['Ingrid','Oyvind'] as $name){
            $character=app(\App\Services\CharacterProfiles::class)->save($this->story,['revision'=>0,'name'=>$name,'views'=>[]]);$characters[]=$character;
            $commands[]=['scope'=>'editor_action','fields'=>['operation'=>'character.view','targets'=>['character'=>$character->id],'input'=>['page_id'=>$this->page->id,'label'=>'Front portrait']]];
        }
        $message=$this->proposal($commands);
        $characters[1]->update(['revision'=>2]);
        $this->apply($message,[0,1])->assertUnprocessable();
        $this->assertDatabaseCount('image_generations',0);
        $message=$this->proposal($commands);
        $this->apply($message,[1])->assertOk();
        $this->assertCount(0,$characters[0]->fresh()->views);
        $this->assertCount(1,$characters[1]->fresh()->views);
    }

    public function test_manual_commands_prepare_character_view_edit_image_and_reorder_pages(): void
    {
        $character=app(\App\Services\CharacterProfiles::class)->save($this->story,['name'=>'Visitor','views'=>[],'revision'=>0]);
        $message=$this->proposal([['scope'=>'editor_action','fields'=>['operation'=>'character.view','targets'=>['character'=>$character->id],'input'=>['page_id'=>$this->page->id,'label'=>'Rear']]]]);
        $this->apply($message)->assertOk();
        $view=$character->fresh()->views[0];
        $this->assertSame('Rear',$view['label']);
        $image=\App\Models\ImageGeneration::findOrFail($view['image_id']);
        $this->assertSame('draft',$image->status);
        $message=$this->proposal([['scope'=>'editor_action','fields'=>['operation'=>'image.draft','targets'=>['page'=>$this->page->id],'input'=>['draft_id'=>$image->id,'name'=>'Rear view','prompt'=>'Rear full body with brown coat','references'=>[],'settings'=>[]]]]]);
        $this->apply($message)->assertOk();
        $this->assertSame('Rear full body with brown coat',$image->fresh()->payload['prompt']);
        $second=$this->story->pages()->create(['position'=>2,'title'=>'Hall']);
        $message=$this->proposal([['scope'=>'editor_action','fields'=>['operation'=>'page.structure','targets'=>[],'input'=>['action'=>'up','page_id'=>$second->id]]]]);
        $this->apply($message)->assertOk();
        $this->assertSame(1,$second->fresh()->position);
    }

    public function test_reviewed_image_edits_preserve_submitted_results_and_recover_old_proposals(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        foreach (['completed','queued'] as $status) {
            $source=app(\App\Services\ImageDrafts::class)->save($this->story,$this->page,['name'=>'Scene','prompt'=>'Original prompt','references'=>[]]);
            if($status==='completed')$source->update(['status'=>$status]);
            $message=$this->proposal([['scope'=>'editor_action','fields'=>['operation'=>'image.draft','targets'=>['page'=>$this->page->id],'input'=>['draft_id'=>$source->id,'name'=>'Scene','prompt'=>'Reviewed prompt','references'=>[],'settings'=>[]]]]]);
            if($status==='queued')$source->update(['status'=>$status]);
            else {$proposal=$message->proposal;unset($proposal['_review']['items'][0]['after']['draft_fingerprint']);$message->update(['proposal'=>$proposal]);}
            $before=$source->fresh()->getAttributes();
            $response=$this->apply($message)->assertOk();
            $draft=\App\Models\ImageGeneration::findOrFail($response->json('result.id'));
            $this->assertNotSame($source->id,$draft->id);$this->assertSame('draft',$draft->status);
            $this->assertSame('Reviewed prompt',$draft->payload['prompt']);$this->assertSame($before,$source->fresh()->getAttributes());
            $this->assertStringContainsString('image='.$draft->id,$response->json('navigate'));
            $count=\App\Models\ImageGeneration::count();$this->apply($message)->assertUnprocessable();$this->assertSame($count,\App\Models\ImageGeneration::count());
        }
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
    }

    public function test_reviewed_video_edits_create_drafts_if_source_was_already_or_just_submitted(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $asset=$this->story->assets()->create(['name'=>'Frame','path'=>'frame.png','mime'=>'image/png','bytes'=>1,'role'=>'scene']);
        $fields=['name'=>'Clip','prompt'=>'Original motion','engine'=>'fastvideo_h3','parameters'=>['aspect_ratio'=>'16:9','seconds'=>5,'megapixels'=>0.4],'first_asset_id'=>$asset->id];
        foreach(['completed','running'] as $status){
            $source=app(\App\Services\VideoDrafts::class)->save($this->story,$fields);
            if($status==='completed')$source->update(['status'=>$status]);
            $message=$this->proposal([['scope'=>'editor_action','fields'=>['operation'=>'video.edit','targets'=>['video'=>$source->id],'input'=>array_replace($fields,['prompt'=>'Reviewed motion'])]]]);
            if($status==='running')$source->update(['status'=>$status]);
            $before=$source->fresh()->getAttributes();
            $response=$this->apply($message)->assertOk();
            $draft=\App\Models\VideoGeneration::findOrFail($response->json('result.id'));
            $this->assertNotSame($source->id,$draft->id);$this->assertSame('draft',$draft->status);$this->assertSame('Reviewed motion',$draft->prompt);
            $this->assertSame($before,$source->fresh()->getAttributes());$this->assertStringContainsString('tab=video',$response->json('navigate'));
        }
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
    }

    public function test_review_cannot_overwrite_an_image_draft_edited_after_proposal(): void
    {
        $source=app(\App\Services\ImageDrafts::class)->save($this->story,$this->page,['prompt'=>'Original']);
        $message=$this->proposal([['scope'=>'editor_action','fields'=>['operation'=>'image.draft','targets'=>['page'=>$this->page->id],'input'=>['draft_id'=>$source->id,'prompt'=>'AI edit']]]]);
        $source->update(['payload'=>['prompt'=>'User edit']]);
        $this->apply($message)->assertUnprocessable();$this->assertSame('User edit',$source->fresh()->payload['prompt']);$this->assertDatabaseCount('image_generations',1);
    }

    public function test_every_advertised_editor_command_has_a_public_handler(): void
    {
        $commands=(new \ReflectionClass(CompanionEditorActions::class))->getConstant('COMMANDS');
        foreach($commands as $name=>[$controller,$method]) {
            $handler=new \ReflectionMethod('App\\Http\\Controllers\\'.$controller,$method);
            $this->assertTrue($handler->isPublic(),$name);
        }
    }
}

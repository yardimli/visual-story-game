<?php
namespace Tests\Feature;

use App\Models\{User,Story,StoryCharacter,ImageGeneration};
use App\Services\{CharacterSets,CharacterLibrary,OpenRouter};
use App\Jobs\GenerateSceneImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Queue,Storage};
use Illuminate\Support\Str;
use Tests\TestCase;

class CharacterSetsTest extends TestCase
{
    use RefreshDatabase;
    private function project(): array {
        Queue::fake();Storage::fake('local');
        $u=User::factory()->create();$u->forceFill(['openrouter_key'=>'test'])->save();$this->actingAs($u);
        $s=Story::create(['user_id'=>$u->id,'title'=>'Cast','premise'=>'Test','style'=>'Painted illustration']);
        $p=$s->pages()->create(['position'=>1,'title'=>'Start']);
        $this->mock(OpenRouter::class,fn($m)=>$m->shouldReceive('imageEndpoints')->andReturn([['supported_parameters'=>['input_references'=>['max'=>16]],'pricing'=>[]]]));
        return [$s,$p];
    }
    private function asset($s,$name='Original') {
        $path=$name.'.png';Storage::disk('local')->put($path,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aX5kAAAAASUVORK5CYII='));
        return $s->assets()->create(['name'=>$name,'path'=>$path,'mime'=>'image/png','bytes'=>68,'role'=>'character']);
    }
    private function data(): array {return ['revision'=>0,'name'=>'Mira','description'=>'Green eyes and a silver braid.','original'=>[], 'sets'=>[['id'=>'winter','name'=>'Winter','modifier'=>'Age 60, red winter coat.','views'=>app(CharacterSets::class)->presets()]]];}
    private function create($s,$data=null) { $r=$this->postJson(route('characters.index',$s),$data??$this->data())->assertCreated();return StoryCharacter::findOrFail($r->json('id')); }
    private function render($s,$p,$c,$key,$revision=null) {return $this->postJson(route('characters.index',$s).'/'.$c->id.'/render',['revision'=>$revision??$c->fresh()->revision,'page_id'=>$p->id,'set_id'=>'winter','view_key'=>$key,'model'=>'test/image','settings'=>[],'request_key'=>(string)Str::uuid()]);}

    public function test_character_speech_defaults_round_trip_and_apply_to_dialog_audio_drafts(): void {
        [$s,$p]=$this->project();$data=$this->data();
        $data['speech_model']=\App\Services\SpeechCatalog::MODELS[1];$data['speech_voice']='Mira voice';
        $c=$this->create($s,$data);
        $this->getJson(route('characters.index',$s))->assertOk()->assertJsonPath('characters.0.speech_model',$data['speech_model'])->assertJsonPath('characters.0.speech_voice','Mira voice');
        $p->update(['visual_document'=>['visuals'=>[['name'=>'Conversation','dialog_frames'=>[['character_id'=>$c->id,'text'=>'Hello from Mira.']]]]]]);
        $drafts=app(\App\Services\AudioDrafts::class);
        $item=collect($drafts->missing($s))->firstWhere('source_text','Hello from Mira.');
        $job=$drafts->save($s,$item);
        $this->assertSame($data['speech_model'],$job->model);$this->assertSame('Mira voice',$job->settings['voice']);
        $data['revision']=$c->revision;$data['speech_model']='invalid';
        $this->putJson(route('characters.index',$s).'/'.$c->id,$data)->assertUnprocessable();
        $data['speech_model']=null;$data['speech_voice']=null;
        $this->putJson(route('characters.index',$s).'/'.$c->id,$data)->assertOk();
        $this->assertNull($c->fresh()->speech_model);
        $legacy=app(\App\Services\CharacterProfiles::class)->save($s,['revision'=>0,'name'=>'Ren','views'=>[],'speech_model'=>\App\Services\SpeechCatalog::MODELS[0],'speech_voice'=>'Ren voice']);
        $this->assertSame('Ren voice',$legacy->speech_voice);
    }

    public function test_character_name_and_full_name_round_trip_without_overwriting_legacy_names(): void {
        [$s,$p]=$this->project();$data=$this->data();$data['full_name']='Mira Dawn';$c=$this->create($s,$data);
        $this->getJson(route('characters.index',$s))->assertOk()->assertJsonPath('characters.0.name','Mira')->assertJsonPath('characters.0.full_name','Mira Dawn');
        $data['revision']=$c->revision;unset($data['full_name']);
        app(CharacterSets::class)->save($s,$data,$c);
        $this->assertSame('Mira Dawn',$c->fresh()->full_name);
        $legacy=app(\App\Services\CharacterProfiles::class)->save($s,['revision'=>0,'name'=>'Ren','full_name'=>'Ren Vale','views'=>[]]);
        $this->assertSame('Ren Vale',$legacy->full_name);
        $data['full_name']=str_repeat('a',256);$data['revision']=$c->fresh()->revision;
        $this->putJson(route('characters.index',$s).'/'.$c->id,$data)->assertUnprocessable();
    }

    public function test_reference_categories_and_ratios_persist_independently(): void {
        [$s,$p]=$this->project();$data=$this->data();
        $data['original']=['aspect_ratio'=>'2:3'];
        $data['sets'][0]['views'][0]['group']='Expressions';$data['sets'][0]['views'][0]['aspect_ratio']='1:1';
        $c=$this->create($s,$data);
        $this->getJson(route('characters.index',$s))->assertOk()->assertJsonPath('characters.0.original.aspect_ratio','2:3')->assertJsonPath('characters.0.sets.0.views.0.group','Expressions')->assertJsonPath('characters.0.sets.0.views.0.aspect_ratio','1:1');
        $data['sets'][0]['views'][0]['aspect_ratio']='bad';
        $this->postJson(route('characters.index',$s),$data)->assertUnprocessable();
    }

    public function test_presets_and_sets_are_unrendered_until_explicitly_selected(): void {
        [$s,$p]=$this->project();$c=$this->create($s);
        $r=$this->getJson(route('characters.index',$s))->assertOk()->assertJsonCount(25,'characters.0.sets.0.views');
        $this->assertSame(['Turnaround'=>5,'Portraits'=>2,'Expressions'=>6,'Actions'=>12],collect($r->json('presets'))->countBy('group')->all());
        $this->assertCount(25,array_unique(array_column($r->json('presets'),'key')));
        $this->assertDatabaseCount('image_generations',0);Queue::assertNothingPushed();
        $this->render($s,$p,$c,'happy')->assertUnprocessable();$this->assertDatabaseCount('image_generations',0);
        $this->render($s,$p,$c,'original')->assertAccepted();
        $job=ImageGeneration::first();$this->assertSame([],$job->references);$this->assertStringContainsString('Green eyes',$job->payload['prompt']);
        $this->assertSame('characters',$job->category);$this->assertSame($job->id,$c->fresh()->original['image_id']);
        $this->render($s,$p,$c,'original')->assertConflict();$this->assertDatabaseCount('image_generations',1);
    }

    public function test_views_combine_original_set_modifier_and_pose_and_use_only_same_set_anchor(): void {
        [$s,$p]=$this->project();$a=$this->asset($s);$front=$this->asset($s,'Winter front');$wrong=$this->asset($s,'Summer front');
        $data=$this->data();$data['original']=['asset_id'=>$a->id];$data['sets'][0]['views'][0]['asset_id']=$front->id;
        $data['sets'][]=['id'=>'summer','name'=>'Summer','modifier'=>'Age 20, yellow shirt.','views'=>app(CharacterSets::class)->presets()];$data['sets'][1]['views'][0]['asset_id']=$wrong->id;
        $c=$this->create($s,$data);$this->render($s,$p,$c,'happy')->assertAccepted();$job=ImageGeneration::first();
        $this->assertSame([$a->id,$front->id],array_column($job->references,'id'));
        $this->assertStringContainsString('Green eyes',$job->payload['prompt']);$this->assertStringContainsString('Age 60, red winter coat.',$job->payload['prompt']);$this->assertStringContainsString('happy smile',$job->payload['prompt']);
        $this->assertStringNotContainsString('yellow shirt',$job->payload['prompt']);
        $this->assertSame('Mira · Winter · Happy',$job->name);
        $this->assertDatabaseCount('image_generations',1);Queue::assertPushed(GenerateSceneImage::class,1);
        $job->update(['status'=>'completed','asset_ids'=>[$front->id]]);
        $r=$this->getJson(route('characters.index',$s))->assertOk();$view=collect($r->json('characters.0.sets.0.views'))->firstWhere('key','happy');
        $this->assertSame('ready',$view['status']);$this->assertSame($front->id,$view['asset_id']);
        $instructions=app(CharacterLibrary::class)->referenceInstructions($s,[$front->id]);$this->assertStringContainsString('Winter',$instructions);$this->assertStringContainsString('Age 60',$instructions);
    }

    public function test_revision_ownership_and_foreign_references_are_enforced(): void {
        [$s,$p]=$this->project();$c=$this->create($s);$data=$this->data();
        $this->putJson(route('characters.index',$s).'/'.$c->id,$data)->assertConflict();
        $this->render($s,$p,$c,'original',0)->assertConflict();
        $other=Story::create(['user_id'=>$s->user_id,'title'=>'Other','premise'=>'Test']);$a=$this->asset($other);$data['original']=['asset_id'=>$a->id];
        $this->postJson(route('characters.index',$s),$data)->assertUnprocessable();
        $this->actingAs(User::factory()->create());$this->render($s,$p,$c,'original')->assertNotFound();
        $this->assertDatabaseCount('image_generations',0);
    }

    public function test_legacy_views_survive_in_default_set_and_characters_have_own_tab(): void {
        [$s,$p]=$this->project();$a=$this->asset($s);
        $c=StoryCharacter::create(['id'=>(string)Str::uuid(),'story_id'=>$s->id,'name'=>'Legacy','description'=>'Original description','views'=>[['label'=>'Existing pose','asset_id'=>$a->id]]]);
        $r=$this->getJson(route('characters.index',$s))->assertOk()->assertJsonCount(26,'characters.0.sets.0.views')->assertJsonPath('characters.0.original.asset_id',$a->id);
        $this->assertSame('Existing pose',$r->json('characters.0.sets.0.views.25.label'));
        $this->get(route('stories.edit',[$s,'tab'=>'characters']))->assertOk()->assertSeeInOrder(['Inventory','Characters','Story bible'])->assertSee('Main character prompt')->assertSee('Create new set');
        $this->get(route('stories.edit',[$s,'tab'=>'story']))->assertOk()->assertDontSee('Main character prompt');
        $this->get(route('stories.edit',[$s,'tab'=>'story','bible'=>'characters']))->assertRedirect(route('stories.edit',[$s,'tab'=>'characters']));
    }

    public function test_existing_sets_gain_action_prompts_without_overwriting_edits_or_rendering(): void {
        [$s,$p]=$this->project();$data=$this->data();
        $data['sets'][0]['views']=array_slice($data['sets'][0]['views'],0,13);
        $c=$this->create($s,$data);
        $r=$this->getJson(route('characters.index',$s))->assertOk()->assertJsonCount(25,'characters.0.sets.0.views');
        $actions=array_values(array_filter($r->json('characters.0.sets.0.views'),fn($v)=>$v['group']==='Actions'));
        $this->assertCount(12,$actions);foreach($actions as $view){$this->assertNotEmpty($view['prompt']);$this->assertNull($view['image_id']);}
        $sets=app(CharacterSets::class)->definitions($c);$sets[0]['views'][13]['prompt']='Walk cautiously with a limp.';
        $c->update(['sets'=>$sets]);
        $sets=app(CharacterSets::class)->definitions($c->fresh());$this->assertCount(25,$sets[0]['views']);$this->assertSame('Walk cautiously with a limp.',$sets[0]['views'][13]['prompt']);
        $this->assertDatabaseCount('image_generations',0);Queue::assertNothingPushed();
    }

    public function test_failed_reference_retry_reuses_image_and_name(): void {
        [$s,$p]=$this->project();$a=$this->asset($s);$data=$this->data();$data['original']=['asset_id'=>$a->id];$c=$this->create($s,$data);
        $this->render($s,$p,$c,'front')->assertAccepted();$job=ImageGeneration::first();$job->update(['status'=>'failed','error'=>'Test']);
        $this->render($s,$p,$c,'front')->assertAccepted()->assertJsonPath('id',$job->id);
        $this->assertDatabaseCount('image_generations',1);$this->assertSame('Mira · Winter · Front view',$job->fresh()->name);
    }
}

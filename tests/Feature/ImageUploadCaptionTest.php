<?php
namespace Tests\Feature;

use App\Models\{User, Story, Asset, LlmRequest};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Cache, Http, Storage};
use Tests\TestCase;

class ImageUploadCaptionTest extends TestCase
{
    use RefreshDatabase;

    private function setupUpload(): Story
    {
        Storage::fake('local');
        config(['story.openrouter_key'=>'test', 'story.openrouter_providers'=>['openai']]);
        $user = User::factory()->create();
        $this->actingAs($user);
        Cache::put('openrouter.models', [[
            'id'=>'openai/gpt-5.5', 'name'=>'OpenAI: GPT-5.5', 'context_length'=>100000,
            'architecture'=>['input_modalities'=>['text','image'], 'output_modalities'=>['text']],
            'pricing'=>['prompt'=>0.000002,'completion'=>0.00001],
        ]], 60);
        return Story::create(['user_id'=>$user->id,'title'=>'Story','premise'=>'Test','llm_model'=>'openai/gpt-5.5']);
    }

    private function response(): array
    {
        return ['id'=>'caption-1','choices'=>[['message'=>['content'=>'["A cat sits on a chair.","The chair is blue.","Sunlight fills the room."]']]],'usage'=>['prompt_tokens'=>100,'completion_tokens'=>30]];
    }

    public function test_uploads_use_selected_vision_model_and_save_caption_and_unique_filename(): void
    {
        $story=$this->setupUpload();
        Http::fake(['*/chat/completions'=>Http::response($this->response())]);
        $payload=['images'=>[UploadedFile::fake()->image('cat.png'),UploadedFile::fake()->image('cat.png')], 'role'=>'scene','model'=>'openai/gpt-5.5'];
        $result=$this->postJson(route('assets.store',$story),$payload)->assertCreated();
        $result->assertJsonPath('assets.0.name','cat.png')->assertJsonPath('assets.1.name','cat.png-2');
        $result->assertJsonPath('assets.0.caption','A cat sits on a chair. The chair is blue. Sunlight fills the room.');
        $this->assertDatabaseCount('assets',2);
        $this->assertSame('openai/gpt-5.5',Asset::first()->caption_model);
        Storage::disk('local')->assertExists(Asset::first()->path);
        Http::assertSent(fn($r)=>$r['model']==='openai/gpt-5.5' && str_starts_with($r['messages'][1]['content'][1]['image_url']['url'],'data:image/png;base64,'));
        $this->assertStringNotContainsString('base64',json_encode(LlmRequest::first()->request_content));
        $this->getJson(route('videos.index',$story))->assertOk()->assertJsonPath('assets.0.caption',Asset::first()->caption);
    }

    public function test_caption_failures_save_images_and_continue_the_batch(): void
    {
        $story=$this->setupUpload();
        Http::fake(['*/chat/completions'=>Http::sequence()
            ->push(['error'=>['message'=>'No']],400)
            ->push($this->response())
            ->push(['choices'=>[['message'=>['content'=>'One sentence.']]],'usage'=>['prompt_tokens'=>1,'completion_tokens'=>1]])
            ->push($this->response())]);
        $files=array_map(fn($name)=>UploadedFile::fake()->image($name),['a.png','b.png','c.png','d.png']);
        $result=$this->postJson(route('assets.store',$story),['images'=>$files,'role'=>'reference'])->assertCreated();
        $result->assertJsonCount(4,'assets')->assertJsonPath('assets.0.caption',null)->assertJsonPath('assets.2.caption',null);
        $this->assertNotEmpty($result->json('assets.0.caption_warning'));
        $this->assertNotEmpty($result->json('assets.1.caption'));
        $this->assertNotEmpty($result->json('assets.3.caption'));
        $this->assertDatabaseCount('assets',4);
        foreach(Asset::all() as $asset) Storage::disk('local')->assertExists($asset->path);
        $this->getJson(route('videos.index',$story))->assertOk()->assertJsonCount(4,'assets');
        $page=$story->pages()->create(['position'=>1,'title'=>'Page']);
        app(\App\Services\UploadedImageLibrary::class)->sync($story,$page);
        $this->assertDatabaseCount('image_generations',4);
    }

    public function test_nonvision_models_allow_upload_but_ownership_is_still_enforced(): void
    {
        $story=$this->setupUpload(); Http::fake();
        $models=Cache::get('openrouter.models');$models[0]['architecture']['input_modalities']=['text'];Cache::put('openrouter.models',$models,60);
        $payload=['images'=>[UploadedFile::fake()->image('a.png')],'role'=>'scene'];
        $this->postJson(route('assets.store',$story),$payload)->assertCreated()->assertJsonPath('assets.0.caption',null);
        $this->actingAs(User::factory()->create())->postJson(route('assets.store',$story),$payload)->assertNotFound();
        Http::assertNothingSent();
        $this->assertDatabaseCount('assets',1);
    }

    public function test_unexpected_caption_service_failure_still_saves_image(): void
    {
        $story=$this->setupUpload();
        $this->mock(\App\Services\ImageCaptioner::class)->shouldReceive('caption')->once()->andThrow(new \RuntimeException('Provider unavailable'));
        $this->postJson(route('assets.store',$story),['images'=>[UploadedFile::fake()->image('a.png')],'role'=>'scene'])
            ->assertCreated()->assertJsonPath('assets.0.caption',null);
        Storage::disk('local')->assertExists(Asset::firstOrFail()->path);
    }
    public function test_retry_caption_updates_existing_asset_and_library_prompt(): void
    {
        $story=$this->setupUpload();
        $story->pages()->create(['position'=>1,'title'=>'Page']);
        Http::fake(['*/chat/completions'=>Http::sequence()->push(['error'=>['message'=>'No']],400)->push($this->response())->push(['error'=>['message'=>'No']],400)]);
        $upload=$this->postJson(route('assets.store',$story),['images'=>[UploadedFile::fake()->image('a.png')],'role'=>'scene'])->assertCreated();
        $asset=Asset::firstOrFail();$path=$asset->path;$name=$asset->name;
        $result=$this->postJson(route('assets.caption',$asset),['model'=>'openai/gpt-5.5'])->assertOk();
        $caption=$result->json('caption');
        $this->assertNotEmpty($caption);
        $this->assertSame($caption,$asset->fresh()->caption);
        $this->assertSame($caption,\App\Models\ImageGeneration::firstOrFail()->payload['prompt']);
        $this->assertSame($path,$asset->fresh()->path);
        $this->assertSame($name,$asset->fresh()->name);
        $this->assertDatabaseCount('assets',1);
        $this->assertDatabaseCount('image_generations',1);
        $this->postJson(route('assets.caption',$asset))->assertUnprocessable();
        $this->assertSame($caption,$asset->fresh()->caption);
        Storage::disk('local')->assertExists($path);
        $this->actingAs(User::factory()->create())->postJson(route('assets.caption',$asset))->assertNotFound();
        Http::assertSentCount(3);
    }

}

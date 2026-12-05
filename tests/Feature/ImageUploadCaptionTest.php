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

    public function test_invalid_caption_or_provider_failure_does_not_save_files(): void
    {
        $story=$this->setupUpload();
        Http::fake(['*/chat/completions'=>Http::sequence()->push($this->response())->push(['error'=>['message'=>'No']],400)]);
        $this->postJson(route('assets.store',$story),['images'=>[UploadedFile::fake()->image('a.png'),UploadedFile::fake()->image('b.png')],'role'=>'scene'])->assertUnprocessable();
        $this->assertDatabaseCount('assets',0);
        $this->assertSame([],Storage::disk('local')->allFiles());
        Http::fake(['*/chat/completions'=>Http::response(['choices'=>[['message'=>['content'=>'One sentence.']]],'usage'=>['prompt_tokens'=>1,'completion_tokens'=>1]])]);
        $this->postJson(route('assets.store',$story),['images'=>[UploadedFile::fake()->image('c.png')],'role'=>'scene'])->assertUnprocessable();
        $this->assertDatabaseCount('assets',0);
    }

    public function test_ownership_and_nonvision_models_are_rejected_before_calling_provider(): void
    {
        $story=$this->setupUpload(); Http::fake();
        $models=Cache::get('openrouter.models');$models[0]['architecture']['input_modalities']=['text'];Cache::put('openrouter.models',$models,60);
        $payload=['images'=>[UploadedFile::fake()->image('a.png')],'role'=>'scene'];
        $this->postJson(route('assets.store',$story),$payload)->assertUnprocessable();
        $this->actingAs(User::factory()->create())->postJson(route('assets.store',$story),$payload)->assertNotFound();
        Http::assertNothingSent();
        $this->assertDatabaseCount('assets',0);
    }
}

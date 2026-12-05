<?php
namespace Tests\Feature;

use App\Models\{User, Story, Asset, ImageGeneration};
use App\Services\UploadedImageLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Queue, Storage};
use Tests\TestCase;

class UploadedImageLibraryTest extends TestCase
{
    use RefreshDatabase;

    public function test_uploads_have_full_library_records_without_generation_and_keep_filenames(): void
    {
        Storage::fake('local'); Queue::fake();
        $u=User::factory()->create(); $this->actingAs($u);
        $s=Story::create(['user_id'=>$u->id,'title'=>'Story','premise'=>'Test']);
        $p=$s->pages()->create(['position'=>1,'title'=>'Page']);
        $caption='A fox sits in snow. Trees stand behind it. The sky is grey.';
        $this->mock(\App\Services\ImageCaptioner::class)->shouldReceive('caption')->once()->andReturn($caption);
        $upload=$this->postJson(route('assets.store',$s),['images'=>[UploadedFile::fake()->image('fox.png')],'role'=>'scene'])->assertCreated();
        $id=$upload->json('assets.0.id'); $jobId=$upload->json('assets.0.library_job.id');
        $upload->assertJsonPath('assets.0.library_job.references',[$id])->assertJsonPath('assets.0.library_job.prompt',$caption);
        $this->assertSame([$id],ImageGeneration::findOrFail($jobId)->asset_ids);
        $library=$this->getJson(route('visuals.show',[$s,$p]))->assertOk();
        $library->assertJsonPath('jobs.0.uploaded',true)->assertJsonPath('jobs.0.prompt',$caption)->assertJsonPath('jobs.0.references',[$id]);
        $library->assertJsonPath('assets.0.name','fox.png');
        $this->putJson('/stories/'.$s->id.'/image-categories/'.$jobId,['category'=>'inventory'])->assertOk();
        $this->putJson(route('images.order',$s),['order'=>[$jobId]])->assertOk();
        $this->patchJson(route('assets.update',$id),['archived'=>true])->assertOk();
        $this->assertSame('inventory',ImageGeneration::findOrFail($jobId)->category);
        $this->assertNotNull(Asset::findOrFail($id)->archived_at);
        $this->assertSame($caption,Asset::findOrFail($id)->caption);
        $this->get(route('images.studio',[$s,$p]))->assertOk()->assertSee('Recreate with AI')->assertSee('Description / prompt')->assertDontSee('uploadedLibraryImages');
        Queue::assertNothingPushed();
    }

    public function test_existing_uploads_are_registered_once_with_original_asset_ids(): void
    {
        $u=User::factory()->create();$this->actingAs($u);
        $s=Story::create(['user_id'=>$u->id,'title'=>'Story','premise'=>'Test']);
        $p=$s->pages()->create(['position'=>1,'title'=>'Page']);
        $a=$s->assets()->create(['name'=>'old.png','path'=>'original.png','mime'=>'image/png','bytes'=>1,'role'=>'character','caption'=>'Old caption. Second sentence. Third sentence.']);
        $library=app(UploadedImageLibrary::class);
        $library->sync($s,$p);$library->sync($s,$p);
        $this->assertDatabaseCount('image_generations',1);
        $job=ImageGeneration::first();
        $this->assertSame('characters',$job->category);$this->assertSame([$a->id],$job->asset_ids);
        $this->assertSame([['id'=>$a->id]],$job->references);
        $this->assertSame('original.png',$a->fresh()->path);
        $this->assertSame('old.png',Asset::withGenerationNames(collect([$a->fresh()]),$s->id)->first()->name);
        $this->actingAs(User::factory()->create())->getJson(route('visuals.show',[$s,$p]))->assertNotFound();
        $this->assertDatabaseCount('image_generations',1);
    }
}

<?php

namespace Tests\Feature;

use App\Models\{Story, User, LlmRequest, ImageGeneration, StorySound, VideoGeneration, StoryCharacter};
use App\Services\{StoryArchive, LlmBudget};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Storage, Queue, Http};
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class StoryArchiveTest extends TestCase
{
    use RefreshDatabase;

    private array $archives = [];

    protected function tearDown(): void
    {
        foreach ($this->archives as $path) @unlink($path);
        parent::tearDown();
    }

    private function story(): Story
    {
        Storage::fake('local');
        $story = Story::create(['user_id' => User::factory()->create()->id, 'title' => 'Portable game', 'premise' => 'Explore.']);
        $story->pages()->create(['position' => 1, 'title' => 'Arrival']);
        return $story;
    }

    private function archive(Story $story): string
    {
        return $this->archives[] = app(StoryArchive::class)->export($story);
    }

    private function changeManifest(string $path, callable $change): void
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $change($manifest);
        $zip->addFromString('manifest.json', json_encode($manifest));
        $zip->close();
    }

    public function test_round_trip_preserves_media_chats_history_and_references_without_charging(): void
    {
        $story = $this->story();
        $page = $story->pages()->first();
        $imageBytes = UploadedFile::fake()->image('picture.png')->getContent();
        Storage::disk('local')->put('picture.png', $imageBytes);
        Storage::disk('local')->put('voice.mp3', 'audio bytes');
        Storage::disk('local')->put('movie.mp4', 'video bytes');
        $asset = $story->assets()->create(['name' => 'Picture', 'path' => 'picture.png', 'mime' => 'image/png', 'bytes' => 11]);
        $sound = StorySound::create(['story_id' => $story->id, 'name' => 'Voice', 'provider' => 'upload', 'path' => 'voice.mp3', 'mime' => 'audio/mpeg']);
        $log = LlmRequest::create(['user_id' => $story->user_id, 'story_id' => $story->id, 'request_key' => Str::uuid(),
            'model' => 'test/model', 'funding' => 'platform', 'status' => 'uncertain', 'reserved' => 800, 'cost' => 123, 'created_at' => now()->subDay(),
            'request_content' => ['prompt' => 'Hello', 'authorization' => 'Bearer secret'], 'response_content' => ['text' => 'World']]);
        $image = ImageGeneration::create(['user_id' => $story->user_id, 'story_id' => $story->id, 'story_page_id' => $page->id,
            'visual_id' => Str::uuid(), 'name' => 'Scene', 'kind' => 'scene', 'request_key' => Str::uuid(), 'status' => 'completed',
            'payload' => ['prompt' => 'A room'], 'references' => [['id' => $asset->id, 'path' => $asset->path]],
            'pricing' => [], 'asset_ids' => [$asset->id], 'llm_request_id' => $log->id, 'started_at' => now()->subDay()]);
        $video = VideoGeneration::create(['user_id' => $story->user_id, 'story_id' => $story->id, 'name' => 'Movie', 'prompt' => 'Move',
            'engine' => 'test', 'engine_version' => 1, 'seed' => 42, 'parameters' => ['seconds' => 5], 'status' => 'completed',
            'first_asset_id' => $asset->id, 'first_path' => $asset->path, 'reference_paths' => [$asset->path], 'output_path' => 'movie.mp4']);
        $story->update(['cover_asset_id' => $asset->id, 'image_order' => [$image->id], 'public_play_token' => Str::random(22),
            'audio_settings' => ['music_id' => $sound->id, 'defaults' => ['examine' => ['click' => $sound->id]]]]);
        $page->update(['visual_document' => ['visuals' => [['id' => 'scene', 'asset_id' => $asset->id, 'intro_video_id' => $video->id,
            'hotspots' => [['target_page_id' => $page->id, 'sound_id' => $sound->id]]]]]]);
        $story->messages()->create(['role' => 'assistant', 'content' => 'Chat preserved', 'proposal' => ['page_id' => $page->id, 'asset_id' => $asset->id]]);
        $story->revisions()->create(['revision' => 1, 'reason' => 'Earlier', 'snapshot' => ['story' => ['cover_asset_id' => $asset->id], 'pages' => [['id' => $page->id, 'title' => 'Earlier arrival']]]]);
        StoryCharacter::create(['id' => Str::uuid(), 'story_id' => $story->id, 'name' => 'Hero', 'views' => [['image_id' => $image->id, 'asset_id' => $asset->id]], 'original'=>['asset_id'=>$asset->id], 'sets'=>[['id'=>'winter','name'=>'Winter','modifier'=>'Red coat','views'=>[['key'=>'front','label'=>'Front','group'=>'Turnaround','prompt'=>'Front view','image_id'=>$image->id]]]]]);
        $path = $this->archive($story);
        $zip = new ZipArchive;
        $zip->open($path);
        $manifest = $zip->getFromName('manifest.json');
        $this->assertStringNotContainsString('user_id', $manifest);
        $this->assertStringNotContainsString('Bearer secret', $manifest);
        $this->assertSame(config('archive.app_version'), json_decode($manifest, true)['app_version']);
        $this->assertSame(4, $zip->numFiles); // Deduplicated image + audio + video + manifest.
        $zip->close();

        $user = User::factory()->create();
        $before = $user->availableCredit();
        Queue::fake(); Http::preventStrayRequests();
        $copy = app(StoryArchive::class)->import($path, $user);
        $newAsset = $copy->assets()->first();
        $newPage = $copy->pages()->first();
        $newImage = ImageGeneration::where('story_id', $copy->id)->first();
        $newSound = StorySound::where('story_id', $copy->id)->first();
        $newVideo = VideoGeneration::where('story_id', $copy->id)->first();
        $this->assertNotSame($story->id, $copy->id);
        $this->assertSame($user->id, $copy->user_id);
        $this->assertNull($copy->public_play_token);
        $this->assertSame($imageBytes, Storage::disk('local')->get($newAsset->path));
        $this->assertSame('audio bytes', Storage::disk('local')->get($newSound->path));
        $this->assertSame('video bytes', Storage::disk('local')->get($newVideo->output_path));
        $this->assertSame($newAsset->id, $copy->cover_asset_id);
        $this->assertSame([$newImage->id], $copy->image_order);
        $this->assertSame($newSound->id, $copy->audio_settings['defaults']['examine']['click']);
        $this->assertSame($newVideo->id, $newPage->visual_document['visuals'][0]['intro_video_id']);
        $this->assertSame($newPage->id, $newPage->visual_document['visuals'][0]['hotspots'][0]['target_page_id']);
        $this->assertSame($newAsset->id, $newImage->references[0]['id']);
        $this->assertSame($newAsset->path, $newImage->references[0]['path']);
        $this->assertSame('Chat preserved', $copy->messages()->first()->content);
        $this->assertSame($newPage->id, $copy->revisions()->first()->snapshot['pages'][0]['id']);
        $this->assertSame($newImage->id, StoryCharacter::where('story_id', $copy->id)->first()->views[0]['image_id']);
        $this->assertSame($newAsset->id, StoryCharacter::where('story_id', $copy->id)->first()->original['asset_id']);
        $this->assertSame($newImage->id, StoryCharacter::where('story_id', $copy->id)->first()->sets[0]['views'][0]['image_id']);
        $importedLog = LlmRequest::where('story_id', $copy->id)->first();
        $this->assertSame('imported', $importedLog->funding);
        $this->assertSame(123, $importedLog->cost);
        $this->assertSame(0, $importedLog->reserved);
        app(LlmBudget::class)->settle($importedLog, 999999, 'completed');
        app(LlmBudget::class)->expireOverdue($user->id);
        $this->artisan('ai:reconcile-image-costs')->assertSuccessful();
        $this->assertSame($before, $user->fresh()->availableCredit());
        $this->assertSame(123, $importedLog->fresh()->cost);
        $this->assertSame('uncertain', $importedLog->fresh()->status);
        Queue::assertNothingPushed();
        $this->actingAs($user)->post(route('stories.restore', [$copy, $copy->revisions()->first()]), ['revision' => $copy->revision])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Earlier arrival', $newPage->fresh()->title);
        // A second import and re-export remain independent and portable.
        $second = app(StoryArchive::class)->import($this->archive($copy), $user);
        $this->assertNotSame($copy->id, $second->id);
        $this->assertSame($imageBytes, Storage::disk('local')->get($second->assets()->first()->path));
    }

    public function test_dashboard_download_and_upload_are_authenticated_and_owner_scoped(): void
    {
        $story = $this->story();
        $this->get(route('stories.export', $story))->assertRedirect(route('login'));
        $other = User::factory()->create();
        $this->actingAs($other)->get(route('stories.export', $story))->assertNotFound();
        $owner = User::find($story->user_id);
        $this->actingAs($owner)->get(route('dashboard'))->assertOk()->assertSee('Import a game')->assertSee('Export game');
        $response = $this->get(route('stories.export', $story))->assertDownload('portable-game.vsg.zip');
        $this->archives[] = $response->baseResponse->getFile()->getPathname();
        $upload = new UploadedFile($this->archive($story), 'game.zip', 'application/zip', null, true);
        $this->actingAs($other)->post(route('stories.import'), ['archive' => $upload])->assertRedirect(route('dashboard'))->assertSessionHasNoErrors();
        $this->assertSame($other->id, Story::latest('id')->first()->user_id);
    }

    public function test_invalid_versions_paths_and_failed_database_import_leave_no_partial_story_or_files(): void
    {
        $story = $this->story();
        Storage::disk('local')->put('image.png', 'bytes');
        $story->assets()->create(['name' => 'Image', 'path' => 'image.png', 'mime' => 'image/png', 'bytes' => 5]);
        $user = User::factory()->create();
        foreach (['version', 'path', 'database', 'checksum', 'zip-slip'] as $case) {
            $path = $this->archive($story);
            $this->changeManifest($path, function (&$m) use ($case) {
                if ($case === 'version') $m['format_version'] = 999;
                if ($case === 'path') $m['tables']['assets'][0]['path'] = '../private.txt';
                if ($case === 'database') unset($m['tables']['stories'][0]['title']);
            });
            if ($case === 'checksum') {
                $zip = new ZipArchive; $zip->open($path);
                $manifest = json_decode($zip->getFromName('manifest.json'), true);
                $zip->addFromString(array_key_first($manifest['media']), 'wrong'); $zip->close();
            }
            if ($case === 'zip-slip') {
                $zip = new ZipArchive; $zip->open($path); $zip->addFromString('../escape', 'bad'); $zip->close();
            }
            $this->actingAs($user)->postJson(route('stories.import'), ['archive' => new UploadedFile($path, 'game.zip', 'application/zip', null, true)])
                ->assertUnprocessable()->assertJsonValidationErrors('archive');
            $this->assertDatabaseCount('stories', 1);
            $this->assertSame([], Storage::disk('local')->allFiles('imports'));
        }
    }

    public function test_in_progress_jobs_are_stopped_and_deleted_pages_and_extraction_links_survive(): void
    {
        $story = $this->story();
        $page = $story->pages()->first();
        $deleted = $story->pages()->create(['position' => 2, 'title' => 'Deleted page']);
        $deleted->delete();
        Storage::disk('local')->put('source.png', 'source');
        $asset = $story->assets()->create(['name' => 'Source', 'path' => 'source.png', 'mime' => 'image/png', 'bytes' => 6]);
        $image = ImageGeneration::create(['user_id' => $story->user_id, 'story_id' => $story->id, 'story_page_id' => $deleted->id,
            'visual_id' => Str::uuid(), 'name' => 'Unfinished', 'kind' => 'scene', 'request_key' => Str::uuid(), 'status' => 'running',
            'payload' => [], 'references' => [], 'pricing' => []]);
        $extraction = \App\Models\SceneExtraction::create(['story_id' => $story->id, 'story_page_id' => $page->id,
            'visual_id' => Str::uuid(), 'source_asset_id' => $asset->id, 'outputs' => [['versions' => [$image->id], 'accepted_asset_id' => $asset->id]]]);
        \App\Models\ContainerPlan::create(['story_id' => $story->id, 'story_page_id' => $page->id, 'visual_id' => Str::uuid(),
            'area_id' => Str::uuid(), 'name' => 'Box', 'prompt' => 'Open', 'bounds' => [], 'contents' => [],
            'source_asset_id' => $asset->id, 'extraction_id' => $extraction->id, 'preview_asset_id' => $asset->id]);
        \App\Models\AudioGeneration::create(['story_id' => $story->id, 'request_key' => Str::uuid(), 'name' => 'Sound',
            'prompt' => 'Wind', 'seconds' => 5, 'status' => 'queued']);
        VideoGeneration::create(['user_id' => $story->user_id, 'story_id' => $story->id, 'name' => 'Pending video', 'prompt' => 'Move',
            'engine' => 'test', 'engine_version' => 1, 'seed' => 42, 'parameters' => [], 'status' => 'running', 'remote_id' => Str::uuid()]);
        $story->messages()->create(['role' => 'assistant', 'content' => '', 'response_partial' => 'Partial answer', 'response_status' => 'running']);
        $user = User::factory()->create();
        Queue::fake();
        $copy = app(StoryArchive::class)->import($this->archive($story), $user);
        $newImage = ImageGeneration::where('story_id', $copy->id)->first();
        $this->assertSame('failed', $newImage->status);
        $this->assertTrue(\App\Models\StoryPage::withTrashed()->find($newImage->story_page_id)->trashed());
        $newExtraction = \App\Models\SceneExtraction::where('story_id', $copy->id)->first();
        $plan = \App\Models\ContainerPlan::where('story_id', $copy->id)->first();
        $this->assertSame($newExtraction->id, $plan->extraction_id);
        $this->assertSame($copy->assets()->first()->id, $plan->source_asset_id);
        $this->assertSame([$newImage->id], $newExtraction->outputs[0]['versions']);
        $this->assertSame('failed', \App\Models\AudioGeneration::where('story_id', $copy->id)->first()->status);
        $video = VideoGeneration::where('story_id', $copy->id)->first();
        $this->assertSame('failed', $video->status);
        $this->assertNull($video->remote_id);
        $this->assertSame('failed', $copy->messages()->first()->response_status);
        $this->assertSame('Partial answer', $copy->messages()->first()->response_partial);
        Queue::assertNothingPushed();
    }

    public function test_missing_media_and_oversized_archives_are_rejected(): void
    {
        $story = $this->story();
        $path = $this->archive($story);
        config(['archive.max_unpacked_bytes' => 1]);
        $this->actingAs(User::factory()->create())->postJson(route('stories.import'), [
            'archive' => new UploadedFile($path, 'game.zip', 'application/zip', null, true),
        ])->assertUnprocessable()->assertJsonValidationErrors('archive');
        $this->assertDatabaseCount('stories', 1);
        $story->assets()->create(['name' => 'Lost', 'path' => 'missing.png', 'mime' => 'image/png', 'bytes' => 5]);
        $this->actingAs(User::find($story->user_id))->getJson(route('stories.export', $story))
            ->assertUnprocessable()->assertJsonValidationErrors('archive');
    }
}

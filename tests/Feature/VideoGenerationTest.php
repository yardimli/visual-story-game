<?php

namespace Tests\Feature;

use App\Models\Story;
use App\Models\User;
use App\Models\VideoGeneration;
use App\Services\CompanionChanges;
use App\Services\VideoDrafts;
use App\Services\VideoRelay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class VideoGenerationTest extends TestCase
{
    use RefreshDatabase;

    private Story $story;

    private array $fields;

    public function test_status_poll_returns_only_requested_status_fields_and_checks_ownership(): void
    {
        $job=$this->queued();
        $other=app(VideoDrafts::class)->save($this->story,$this->fields);
        DB::enableQueryLog();
        $response=$this->getJson(route('videos.status',[$this->story,'ids'=>[$job->id]]))->assertOk()
            ->assertJsonCount(1,'jobs')->assertJsonPath('jobs.0.id',$job->id)->assertJsonMissingPath('jobs.0.prompt')
            ->assertJsonMissingPath('jobs.0.parameters')->assertJsonMissingPath('assets')->assertJsonMissingPath('engines');
        $this->assertStringNotContainsString($other->id,$response->getContent());
        $queries=collect(DB::getQueryLog())->pluck('query')->filter(fn($sql)=>str_contains($sql,'from "video_generations"'))->implode(' ');
        $this->assertNotEmpty($queries);
        $this->assertStringNotContainsString('"prompt"',$queries);
        $this->assertStringNotContainsString('select *',$queries);
        $this->getJson(route('videos.status',[$this->story,'ids'=>[(string)Str::uuid()]]))->assertOk()->assertJsonCount(1,'missing_ids');
        $this->getJson(route('videos.status',[$this->story,'ids'=>['invalid']]))->assertUnprocessable();
        $this->actingAs(User::factory()->create())->getJson(route('videos.status',[$this->story,'ids'=>[$job->id]]))->assertNotFound();
    }

    public function test_lightning_mode_is_boolean_and_legacy_step_counts_are_removed_when_queued(): void
    {
        $fields=array_replace($this->fields,['engine'=>'minimax_h3_reference']);
        $fields['parameters']['steps']=27;
        $job=app(VideoDrafts::class)->save($this->story,$fields);
        $this->assertTrue($job->parameters['lightning']);
        $this->assertArrayNotHasKey('steps',$job->parameters);
        $job->parameters=array_replace($job->parameters,['lightning'=>true,'steps'=>99]);
        $job->engine_version=1;
        $job->save();
        app(VideoDrafts::class)->queue($job);
        $this->assertTrue($job->fresh()->parameters['lightning']);
        $this->assertArrayNotHasKey('steps',$job->fresh()->parameters);
        $this->assertSame(2,$job->fresh()->engine_version);
        $fields['parameters']['lightning']='false';
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(VideoDrafts::class)->validate($this->story,$fields);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        // Deterministic named IDs must not inherit unique-job locks from earlier test databases.
        config(['video.mode' => 'hub', 'cache.stores.file.driver' => 'array']);
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->story = Story::create(['user_id' => $user->id, 'title' => 'Video test', 'premise' => 'Test']);
        $file = UploadedFile::fake()->image('frame.png', 64, 64);
        $path = $file->store('frames', 'local');
        $asset = $this->story->assets()->create(['name' => 'First', 'path' => $path, 'mime' => 'image/png', 'bytes' => $file->getSize(), 'role' => 'scene']);
        $this->fields = ['name' => 'Door opens', 'prompt' => 'Open the door', 'engine' => 'fastvideo_h3',
            'parameters' => ['aspect_ratio' => '16:9', 'seconds' => 5, 'megapixels' => 0.4], 'first_asset_id' => $asset->id];
    }

    public function test_reference_drafts_validate_and_snapshot_images_for_the_worker(): void
    {
        $fields = array_replace($this->fields, ['engine' => 'minimax_h3_reference', 'reference_asset_ids' => [$this->fields['first_asset_id']]]);
        $job = app(VideoDrafts::class)->save($this->story, $fields);
        app(VideoDrafts::class)->queue($job);
        $this->assertCount(1, $job->reference_paths);
        Storage::disk('local')->assertExists($job->reference_paths[0]);
        $this->assertArrayNotHasKey('reference_paths', $job->presentation());
        $this->token('worker', 'reference-worker');
        $headers = ['Authorization' => 'Bearer reference-worker'];
        $claim = $this->postJson('/api/video/worker/claim', ['worker_id' => 'gpu', 'engines' => ['minimax_h3_reference' => 2]], $headers)->assertOk()->assertJsonPath('reference_count', 1)->json();
        $headers['X-Video-Claim'] = $claim['claim_key'];
        $this->get('/api/video/worker/'.$job->id.'/frames/reference_0', $headers)->assertOk();
        $this->get('/api/video/worker/'.$job->id.'/frames/reference_1', $headers)->assertNotFound();
        $this->get('/api/video/worker/'.$job->id.'/frames/reference_0')->assertUnauthorized();
        $this->postJson(route('videos.index', $this->story), array_replace($fields, ['engine' => 'fastvideo_h3']))->assertUnprocessable();
        $this->postJson(route('videos.index', $this->story), array_replace($fields, ['reference_asset_ids' => [999999]]))->assertUnprocessable();
        $this->postJson(route('videos.index', $this->story), array_replace($fields, ['reference_asset_ids' => array_fill(0, 10, $fields['first_asset_id'])]))->assertUnprocessable();
        $other = Story::create(['user_id' => $this->story->user_id, 'title' => 'Other', 'premise' => 'Other']);
        $foreign = $other->assets()->create(['name' => 'Other', 'path' => 'other.png', 'mime' => 'image/png', 'bytes' => 1, 'role' => 'scene']);
        $this->postJson(route('videos.index', $this->story), array_replace($fields, ['reference_asset_ids' => [$foreign->id]]))->assertUnprocessable();
    }

    public function test_relay_import_preserves_reference_order_and_checks_missing_files(): void
    {
        $this->token('relay', 'references');
        $headers = ['Authorization' => 'Bearer references', 'Accept' => 'application/json'];
        $metadata = array_replace($this->fields, ['engine' => 'minimax_h3_reference', 'engine_version' => 2, 'seed' => 123, 'reference_count' => 2]);
        $data = ['job_id' => (string) Str::uuid(), 'metadata' => json_encode($metadata), 'first' => UploadedFile::fake()->image('first.png'),
            'references' => [UploadedFile::fake()->image('front.png', 32, 32), UploadedFile::fake()->image('rear.png', 64, 64)]];
        $job = $this->post('/api/video/relay', $data, $headers)->assertCreated()->assertJsonPath('reference_count', 2)->json();
        $stored = VideoGeneration::findOrFail($job['id']);
        $this->assertSame(32, getimagesize(Storage::disk('local')->path($stored->reference_paths[0]))[0]);
        $this->assertSame(64, getimagesize(Storage::disk('local')->path($stored->reference_paths[1]))[0]);
        $data['job_id'] = (string) Str::uuid();
        unset($data['references']);
        $this->post('/api/video/relay', $data, $headers)->assertUnprocessable();
    }

    public function test_completed_videos_bill_duration_once_and_relay_hub_copy_is_not_billed(): void
    {
        foreach ([5, 15] as $seconds) {
            $fields=$this->fields; $fields['parameters']['seconds']=$seconds;
            $job=app(VideoDrafts::class)->save($this->story,$fields);
            $job->update(['status'=>'running','remote_id'=>(string) Str::uuid()]);
            $file=UploadedFile::fake()->createWithContent('video.mp4',pack('N',24).'ftypisom'.str_repeat("x",32));
            app(\App\Services\VideoFiles::class)->complete($job,$file->getPathname());
            app(\App\Services\VideoFiles::class)->complete($job,$file->getPathname());
            $this->assertDatabaseHas('llm_requests',['request_key'=>$job->id,'cost'=>$seconds*50000]);
        }
        $this->assertSame(1000000,User::find($this->story->user_id)->llm_spent);
        $hub=VideoGeneration::create(['name'=>'Relay copy','engine'=>'fastvideo_h3','engine_version'=>1,'prompt'=>'Test','parameters'=>['seconds'=>5],'seed'=>1,'status'=>'running']);
        app(\App\Services\VideoFiles::class)->complete($hub,$file->getPathname());
        $this->assertDatabaseCount('llm_requests',2);
        $this->assertNull($hub->fresh()->llm_request_id);
    }

    public function test_pending_video_cards_include_source_frame_urls(): void
    {
        $fields = $this->fields + ['last_asset_id' => $this->fields['first_asset_id']];
        $job = app(VideoDrafts::class)->save($this->story, $fields);
        $this->getJson(route('videos.index', $this->story))->assertOk()
            ->assertJsonPath('jobs.0.first_frame_url', route('assets.show', $fields['first_asset_id']))
            ->assertJsonPath('jobs.0.last_frame_url', route('assets.show', $fields['last_asset_id']));
        $job->update(['last_asset_id' => null]);
        $this->assertNull($job->presentation()['last_frame_url']);
    }

    public function test_relay_queues_on_existing_worker_and_hub_does_not(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $hub = $this->queued();
        \Illuminate\Support\Facades\Queue::assertNotPushed(\App\Jobs\SyncVideo::class);
        config(['video.mode' => 'relay']);
        $local = $this->queued();
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SyncVideo::class,
            fn ($job) => $job->videoId === $local->id && $job->queue === 'video'
                && $job->connection === 'database' && $job->tries === 0 && $job->timeout < 240);
        $this->assertSame('forwarding', $local->status);
    }

    public function test_relay_poll_releases_until_complete_and_stops_for_deleted_jobs(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        config(['video.mode' => 'relay']);
        $video = $this->queued();
        $relay = \Mockery::mock(VideoRelay::class);
        $relay->shouldReceive('sync')->once()->andReturnUsing(fn ($job) => $job->update(['status' => 'running']));
        $queued = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $queued->shouldReceive('release')->once()->with(15);
        $poll = new \App\Jobs\SyncVideo($video->id);
        $poll->setJob($queued);
        $poll->handle($relay);

        $relay = \Mockery::mock(VideoRelay::class);
        $relay->shouldReceive('sync')->once()->andReturnUsing(fn ($job) => $job->update(['status' => 'completed']));
        $poll->setJob(\Mockery::mock(\Illuminate\Contracts\Queue\Job::class));
        $poll->handle($relay);
        $video->delete();
        $poll->handle($relay);
    }

    public function test_video_worker_recovers_preexisting_relay_jobs(): void
    {
        $video = $this->queued();
        config(['video.mode' => 'relay']);
        \Illuminate\Support\Facades\Queue::fake();
        event(new \Illuminate\Queue\Events\Looping('database', 'images,audio'));
        \Illuminate\Support\Facades\Queue::assertNotPushed(\App\Jobs\SyncVideo::class);
        event(new \Illuminate\Queue\Events\Looping('database', 'images,audio,video'));
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SyncVideo::class,
            fn ($job) => $job->videoId === $video->id && $job->queue === 'video');
    }

    public function test_frame_picker_uses_image_card_order_and_categories(): void
    {
        $page = $this->story->pages()->create(['position' => 1, 'title' => 'Hall']);
        $first = $this->story->assets()->first();
        $second = $first->replicate();
        $second->name = 'Second';
        $second->save();
        $drafts = app(\App\Services\ImageDrafts::class);
        $one = $drafts->save($this->story, $page, ['prompt' => 'One']);
        $two = $drafts->save($this->story, $page, ['prompt' => 'Two']);
        $one->update(['status' => 'completed', 'asset_ids' => [$first->id], 'category' => 'inventory']);
        $two->update(['status' => 'completed', 'asset_ids' => [$second->id], 'category' => 'change_state']);
        $this->story->update(['image_order' => [$one->id, $two->id]]);
        $this->getJson(route('videos.index', $this->story))->assertOk()
            ->assertJsonPath('assets.0.id', $first->id)
            ->assertJsonPath('assets.0.category', 'inventory')
            ->assertJsonPath('assets.1.id', $second->id)
            ->assertJsonPath('assets.1.category', 'change_state')
            ->assertJsonPath('image_categories.inventory', 'Inventory');
    }

    public function test_scene_video_selection_playback_payload_frames_and_delete_cleanup(): void
    {
        $video = $this->queued();
        $video->update(['status' => 'completed', 'output_path' => 'videos/'.$video->id.'/result.mp4']);
        $visual = ['id' => (string) Str::uuid(), 'kind' => 'scene', 'name' => 'Hall', 'asset_id' => null,
            'prompt' => '', 'hotspots' => [['id'=>(string) Str::uuid(),'label'=>'Watch','action'=>'examine','overlay'=>false,'x'=>0,'y'=>0,'width'=>0.2,'height'=>0.2,'action_video_id'=>$video->id,'action_video_pause_music'=>true]], 'intro_video_id' => $video->id, 'intro_video_repeat' => true, 'intro_video_pause_music' => true];
        $document = app(\App\Services\SceneDocument::class)->validate($this->story, ['visuals' => [$visual]]);
        $this->assertTrue($document['visuals'][0]['intro_video_repeat']);
        $this->assertSame($video->id,$document['visuals'][0]['hotspots'][0]['action_video_id']);
        $this->assertTrue($document['visuals'][0]['hotspots'][0]['action_video_pause_music']);
        $this->assertTrue($document['visuals'][0]['intro_video_pause_music']);
        $page = $this->story->pages()->create(['position' => 1, 'title' => 'Hall', 'visual_document' => $document]);
        $this->get(route('stories.play', [$this->story, 'page' => $page->id, 'skip_first_video' => 1]))
            ->assertOk()->assertViewHas('game', fn ($game) => $game['start']['skipFirstVideo'] === true
                && $game['videos']->first()['id'] === $video->id);
        $this->get(route('videos.frame', [$this->story, $video, 'first']))->assertOk();
        $this->get(route('videos.frame', [$this->story, $video, 'last']))->assertNotFound();
        $this->deleteJson('/stories/'.$this->story->id.'/videos/'.$video->id)->assertNoContent();
        $this->assertNull($page->fresh()->visual_document['visuals'][0]['intro_video_id']);
        $this->assertNull($page->fresh()->visual_document['visuals'][0]['hotspots'][0]['action_video_id']);
    }

    public function test_scene_rejects_unfinished_and_foreign_videos(): void
    {
        $video = $this->queued();
        $visual = ['id' => (string) Str::uuid(), 'kind' => 'scene', 'name' => 'Hall', 'asset_id' => null,
            'prompt' => '', 'hotspots' => [['id'=>(string) Str::uuid(),'label'=>'Watch','action'=>'examine','overlay'=>false,'x'=>0,'y'=>0,'width'=>0.2,'height'=>0.2,'action_video_id'=>$video->id,'action_video_pause_music'=>true]], 'intro_video_id' => $video->id];
        foreach (['queued', 'foreign'] as $case) {
            if ($case === 'foreign') $video->update(['status' => 'completed', 'story_id' => Story::create([
                'user_id' => $this->story->user_id, 'title' => 'Other', 'premise' => 'Other'])->id]);
            try {
                app(\App\Services\SceneDocument::class)->validate($this->story, ['visuals' => [$visual]]);
                $this->fail('Invalid video was accepted');
            } catch (\Illuminate\Validation\ValidationException $error) {
                $this->assertArrayHasKey('visuals.0.intro_video_id', $error->errors());
                $this->assertArrayHasKey('visuals.0.hotspots.0.action_video_id', $error->errors());
            }
        }
        $this->get(route('videos.frame', [$this->story, $video, 'first']))->assertNotFound();
    }

    public function test_video_archive_restore_preserves_file_and_checks_ownership(): void
    {
        $job = $this->queued();
        $job->update(['status' => 'completed', 'output_path' => 'videos/test.mp4']);
        Storage::disk('local')->put('videos/test.mp4', 'video bytes');
        $url = '/stories/'.$this->story->id.'/videos/'.$job->id.'/archive';
        $this->patchJson($url, ['archived' => true])->assertOk()->assertJsonPath('archived', true);
        Storage::disk('local')->assertExists('videos/test.mp4');
        $this->getJson(route('videos.index', $this->story))->assertOk()->assertJsonPath('jobs.0.archived', true);
        $this->get(route('videos.file', [$this->story, $job]))->assertOk();
        $this->patchJson($url, ['archived' => false])->assertOk()->assertJsonPath('archived', false);
        $this->actingAs(User::factory()->create())->patchJson($url, ['archived' => true])->assertNotFound();
    }

    public function test_active_and_used_videos_cannot_be_archived(): void
    {
        $job = $this->queued();
        $url = '/stories/'.$this->story->id.'/videos/'.$job->id.'/archive';
        $this->patchJson($url, ['archived' => true])->assertConflict();
        $job->update(['status' => 'completed']);
        $page = $this->story->pages()->create(['title' => 'Room', 'position' => 0, 'visual_document' => ['visuals' => [['intro_video_id' => $job->id]]]]);
        $this->patchJson($url, ['archived' => true])->assertConflict();
        $page->update(['visual_document' => ['visuals' => [['hotspots' => [['action_video_id' => $job->id]]]]]]);
        $this->patchJson($url, ['archived' => true])->assertConflict();
        $this->getJson(route('videos.index', $this->story))->assertOk()->assertJsonPath('jobs.0.in_use', true);
    }

    public function test_archived_draft_must_be_restored_before_queueing(): void
    {
        $job = app(VideoDrafts::class)->save($this->story, $this->fields);
        $base = '/stories/'.$this->story->id.'/videos/'.$job->id;
        $this->patchJson($base.'/archive', ['archived' => true])->assertOk();
        $this->postJson($base.'/queue')->assertConflict();
        $this->patchJson($base.'/archive', ['archived' => false])->assertOk();
        $this->postJson($base.'/queue')->assertAccepted();
    }

    public function test_queued_cancellation_is_terminal_and_owned(): void
    {
        $job = $this->queued();
        $url = '/stories/'.$this->story->id.'/videos/'.$job->id.'/cancel';
        $this->postJson($url)->assertOk()->assertJsonPath('status', 'cancelled');
        $this->postJson($url)->assertOk()->assertJsonPath('status', 'cancelled');
        $this->actingAs(User::factory()->create())->postJson($url)->assertNotFound();
    }

    public function test_running_cancellation_waits_for_worker_and_rejects_late_completion(): void
    {
        $job = $this->queued();
        $this->token('worker', 'cancel-worker');
        $headers = ['Authorization' => 'Bearer cancel-worker'];
        $claim = $this->postJson('/api/video/worker/claim', ['worker_id' => 'gpu', 'engines' => ['fastvideo_h3' => 1]], $headers)->assertOk()->json();
        $headers['X-Video-Claim'] = $claim['claim_key'];
        $base = '/api/video/worker/'.$job->id;
        $this->postJson($base.'/heartbeat', ['status' => 'running', 'prompt_id' => 'comfy-job'], $headers)->assertOk();
        $this->postJson('/stories/'.$this->story->id.'/videos/'.$job->id.'/cancel')->assertOk()->assertJsonPath('status', 'cancelling');
        $this->postJson($base.'/heartbeat', ['status' => 'failed'], $headers)->assertOk()->assertJsonPath('status', 'cancelling');
        $this->postJson($base.'/complete', [], $headers)->assertConflict();
        $this->postJson('/api/video/worker/claim', ['worker_id' => 'gpu', 'engines' => ['fastvideo_h3' => 1]], $headers)->assertOk()->assertJsonPath('id', $job->id);
        $this->postJson($base.'/heartbeat', ['status' => 'cancelled'], $headers)->assertOk()->assertJsonPath('status', 'cancelled');
        $this->postJson($base.'/heartbeat', ['status' => 'running'], $headers)->assertOk()->assertJsonPath('status', 'cancelled');
        $this->postJson($base.'/complete', [], $headers)->assertConflict();
        $this->assertNull($job->fresh()->llm_request_id);
    }

    public function test_relay_forwards_cancellation_and_keeps_it_pending_until_acknowledged(): void
    {
        config(['video.mode' => 'relay', 'video.hub_url' => 'https://hub.test', 'video.relay_token' => 'secret']);
        $job = $this->queued();
        $remote = (string) Str::uuid();
        $job->update(['remote_id' => $remote, 'status' => 'cancelling']);
        Http::fake([
            'https://hub.test/api/video/relay/'.$remote.'/cancel' => Http::sequence()->push(['status' => 'cancelling'])->push(['status' => 'cancelled']),
            'https://hub.test/api/video/relay/'.$remote => Http::sequence()->push(['status' => 'running', 'progress' => 20])->push(['status' => 'cancelled', 'progress' => 20]),
        ]);
        app(VideoRelay::class)->sync($job);
        $this->assertSame('cancelling', $job->fresh()->status);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/cancel'));
        app(VideoRelay::class)->sync($job);
        $this->assertSame('cancelled', $job->fresh()->status);
    }

    public function test_new_defaults_preserve_explicit_settings(): void
    {
        foreach (['fastvideo_h3', 'minimax_h3_reference'] as $engine) {
            $fields = array_replace($this->fields, ['engine' => $engine, 'parameters' => []]);
            $job = app(VideoDrafts::class)->save($this->story, $fields);
            $this->assertSame('16:9', $job->parameters['aspect_ratio']);
            $this->assertEquals(0.6, $job->parameters['megapixels']);
            $fields['parameters'] = ['aspect_ratio' => '1:1', 'megapixels' => 0.4];
            if ($engine === 'minimax_h3_reference') $fields['parameters']['lightning'] = false;
            $saved = app(VideoDrafts::class)->save($this->story, $fields);
            $this->assertSame('1:1', $saved->parameters['aspect_ratio']);
            $this->assertEquals(0.4, $saved->parameters['megapixels']);
            if ($engine === 'minimax_h3_reference') $this->assertFalse($saved->parameters['lightning']);
        }
    }

    public function test_comfy_relay_import_accepts_text_without_frames_and_four_edit_references(): void
    {
        $this->token('relay', 'image-relay');
        $headers = ['Authorization'=>'Bearer image-relay', 'Accept'=>'application/json'];
        foreach (['ideogram_t2i'=>0, 'ideogram_edit'=>4, 'minimax_h3_image_t2i'=>0, 'minimax_h3_image_edit'=>4] as $engine=>$count) {
            $metadata = ['name'=>'Garden','prompt'=>'Light rain','engine'=>$engine,'engine_version'=>1,
                'parameters'=>['resolution'=>'4K','aspect_ratio'=>'16:9','enhancer'=>'off'],
                'seed'=>100,'reference_count'=>$count];
            $data = ['job_id'=>(string) Str::uuid(), 'metadata'=>json_encode($metadata)];
            for ($i=0; $i<$count; ++$i) $data['references'][] = UploadedFile::fake()->image("ref$i.png", 64+$i, 64);
            $job = $this->post('/api/video/relay', $data, $headers)->assertCreated()
                ->assertJsonPath('reference_count', $count)->json();
            $this->assertNull(VideoGeneration::find($job['id'])->first_path);
            $this->post('/api/video/relay', $data, $headers)->assertOk()->assertJsonPath('id',$job['id']);
        }
    }

    public function test_dreamcover_catalog_is_private_and_shared_queue_respects_arrival_order(): void
    {
        $this->token('relay','dreamcover-art');
        $this->token('relay','dev');
        $this->token('worker','windows');
        $headers=['Authorization'=>'Bearer dreamcover-art'];
        $endpoint='/api/video/relay';
        $this->getJson($endpoint.'/catalog')->assertUnauthorized();
        $this->getJson($endpoint.'/catalog',$headers)->assertOk()->assertJsonCount(6,'models')
            ->assertJsonCount(2,'videos')->assertJsonMissingPath('models.moss_edit.workflow')
            ->assertJsonMissingPath('videos.fastvideo_h3.parameters.seconds.node');
        $local=$this->queued();
        $metadata=['engine'=>'moss_t2i','name'=>'A','engine_version'=>1,'seed'=>42,'prompt'=>'Sky',
            'parameters'=>['enhancer'=>'off','aspect_ratio'=>'1:1','resolution'=>'1 MP']];
        $batch=(string)Str::uuid();
        $remote=$this->postJson($endpoint,['job_id'=>(string)Str::uuid(),'batch_id'=>$batch,
            'metadata'=>json_encode($metadata)],$headers)->assertCreated()->json('id');
        $this->getJson($endpoint.'/'.$remote,$headers)->assertJsonPath('queue_position',2)
            ->assertJsonPath('origin_batch_id',$batch)->assertJsonPath('output_type','image/png');
        $this->getJson($endpoint.'/'.$remote,['Authorization'=>'Bearer dev'])->assertNotFound();
        $this->postJson($endpoint.'/'.$remote.'/cancel',[],['Authorization'=>'Bearer dev'])->assertNotFound();
        $claim=['worker_id'=>'machine','engines'=>['fastvideo_h3'=>1,'moss_t2i'=>1]];
        $auth=['Authorization'=>'Bearer windows'];
        $this->postJson('/api/video/worker/claim',$claim,$auth)->assertJsonPath('application','vsg')->assertJsonPath('id',$local->id);
        $local->update(['status'=>'completed']);
        $this->postJson('/api/video/worker/claim',$claim,$auth)->assertJsonPath('application','dreamcover')->assertJsonPath('id',$remote);
    }

    private function token(string $role, string $plain): int
    {
        return DB::table('video_access_tokens')->insertGetId(['role' => $role, 'name' => $plain, 'token_hash' => hash('sha256', $plain), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function queued(): VideoGeneration
    {
        $job = app(VideoDrafts::class)->save($this->story, $this->fields);
        app(VideoDrafts::class)->queue($job);

        return $job->fresh();
    }

    public function test_credentials_can_be_issued_and_rotated_without_any_user_account(): void
    {
        User::query()->delete();
        $this->artisan('videos:token worker windows-gpu')->assertSuccessful();
        $record = DB::table('video_access_tokens')->sole();
        $this->assertNull($record->user_id);
        $this->artisan('videos:token worker windows-gpu')->assertSuccessful();
        $rotated = DB::table('video_access_tokens')->sole();
        $this->assertSame($record->id, $rotated->id);
        $this->assertNotSame($record->token_hash, $rotated->token_hash);
        $this->artisan('videos:token relay local-development')->assertSuccessful();
        $this->assertDatabaseCount('video_access_tokens', 2);
    }

    public function test_migration_preserves_existing_credentials_and_imported_jobs_without_account_dependency(): void
    {
        $tokenId = $this->token('relay', 'legacy-relay');
        DB::table('video_access_tokens')->where('id', $tokenId)->update(['user_id' => $this->story->user_id]);
        $job = $this->queued();
        $job->update(['story_id' => null, 'origin_token_id' => $tokenId, 'origin_job_id' => (string) Str::uuid()]);
        $migration = require database_path('migrations/2026_11_20_000002_make_video_credentials_installation_scoped.php');
        $migration->up();
        User::whereKey($this->story->user_id)->delete();
        $this->assertNull($job->fresh()->user_id);
        $this->assertDatabaseHas('video_access_tokens', ['id' => $tokenId, 'token_hash' => hash('sha256', 'legacy-relay'), 'user_id' => null]);
        $this->getJson('/api/video/relay/'.$job->id, ['Authorization' => 'Bearer legacy-relay'])->assertOk();
    }

    public function test_drafts_validate_ownership_and_queue_snapshots_once(): void
    {
        $url = '/stories/'.$this->story->id.'/videos';
        $job = $this->postJson($url, $this->fields)->assertCreated()->json();
        $this->assertSame('draft', $job['status']);
        $this->postJson($url.'/'.$job['id'].'/queue')->assertAccepted()->assertJsonPath('status', 'queued');
        $this->postJson($url.'/'.$job['id'].'/queue')->assertAccepted();
        $this->assertDatabaseCount('video_generations', 1);
        $model = VideoGeneration::find($job['id']);
        Storage::disk('local')->assertExists($model->first_path);
        $this->patchJson($url.'/'.$job['id'], $this->fields)->assertConflict();
        $bad = $this->fields;
        $bad['parameters']['seconds'] = 16;
        $this->postJson($url, $bad)->assertUnprocessable();
        $bad = $this->fields;
        $bad['parameters']['unknown'] = 1;
        $this->postJson($url, $bad)->assertUnprocessable();
        $this->actingAs(User::factory()->create());
        $this->getJson($url)->assertNotFound();
        $this->postJson($url.'/'.$job['id'].'/queue')->assertNotFound();
    }

    public function test_worker_s3_completion_verifies_cloudfront_and_charges_once(): void
    {
        config(['video.cloudfront_url'=>'https://cdn.example', 'video.bucket_folder'=>'renders']);
        $this->token('worker','gpu');
        $job = $this->queued();
        $headers = ['Authorization'=>'Bearer gpu'];
        $claim = $this->postJson('/api/video/worker/claim', ['worker_id'=>'pc','engines'=>['fastvideo_h3'=>1]], $headers)->assertOk()->json();
        $headers['X-Video-Claim'] = $claim['claim_key'];
        $endpoint = '/api/video/worker/'.$job->id.'/complete';
        $bytes = pack('N', 24).'ftypisom'.str_repeat("\0", 32);
        $hash = hash('sha256', $bytes);
        $url = 'https://cdn.example/renders/'.$hash.'.mp4';
        Http::fake([$url=>Http::sequence()->push('wrong bytes')->push($bytes)]);
        $data = ['transfer'=>'s3','sha256'=>$hash];
        $this->postJson($endpoint, ['transfer'=>'s3','sha256'=>'../bad'], $headers)->assertUnprocessable();
        $this->postJson($endpoint, $data, $headers)->assertServerError();
        $this->assertNull($job->fresh()->output_path);
        $this->postJson($endpoint, $data, $headers)->assertOk()->assertJsonPath('output_via_cloudfront', true);
        $this->postJson($endpoint, $data, $headers)->assertOk();
        Http::assertSentCount(2);
        $this->assertSame($bytes, Storage::disk('local')->get($job->fresh()->output_path));
        $this->assertSame(250000, User::find($job->user_id)->llm_spent);
    }

    public function test_worker_claim_is_exclusive_and_upload_is_idempotent(): void
    {
        $this->token('worker', 'gpu');
        $job = $this->queued();
        $headers = ['Authorization' => 'Bearer gpu'];
        $claim = $this->postJson('/api/video/worker/claim', ['worker_id' => 'pc', 'engines' => ['fastvideo_h3' => 1]], $headers)->assertOk()->json();
        $this->postJson('/api/video/worker/claim', ['worker_id' => 'other', 'engines' => ['fastvideo_h3' => 1]], $headers)->assertNoContent();
        $this->postJson('/api/video/worker/claim', ['worker_id' => 'pc', 'engines' => ['fastvideo_h3' => 1]], $headers)->assertJsonPath('id', $job->id);
        $base = '/api/video/worker/'.$job->id;
        $this->getJson($base.'/frames/first', $headers)->assertNotFound();
        $headers['X-Video-Claim'] = $claim['claim_key'];
        $this->get($base.'/frames/first', $headers)->assertOk();
        $this->postJson($base.'/heartbeat', ['status' => 'running', 'prompt_id' => 'comfy-id'], $headers)->assertOk();
        $this->assertNotNull($job->fresh()->started_at);
        $this->postJson($base.'/heartbeat', ['status' => 'claimed'], $headers)->assertConflict();
        $bytes = pack('N', 24).'ftypisom'.str_repeat("\0", 32);
        $file = UploadedFile::fake()->createWithContent('result.mp4', $bytes);
        $this->post($base.'/complete', ['video' => $file, 'sha256' => hash('sha256', $bytes)], $headers)->assertOk()->assertJsonPath('status', 'completed');
        $this->post($base.'/complete', [], $headers)->assertOk();
        $this->assertSame(250000, User::find($job->user_id)->llm_spent);
        $this->assertDatabaseCount('llm_requests', 1);
        $this->assertDatabaseHas('llm_requests', ['id'=>$job->fresh()->llm_request_id, 'cost'=>250000, 'funding'=>'platform']);
        $this->get(route('ai.edit'))->assertOk()->assertSee('Video · Door opens');

        $this->get(route('videos.file', [$this->story, $job]))->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->postJson($base.'/heartbeat', ['status' => 'failed', 'error' => 'late callback'], $headers)->assertJsonPath('status', 'completed');
    }

    public function test_relay_import_is_scoped_idempotent_and_hub_only(): void
    {
        $this->token('relay', 'local');
        $this->token('relay', 'another');
        $metadata = $this->fields + ['engine_version' => 1, 'seed' => 123];
        $data = ['job_id' => (string) Str::uuid(), 'metadata' => json_encode($metadata), 'first' => UploadedFile::fake()->image('first.png')];
        $headers = ['Authorization' => 'Bearer local', 'Accept' => 'application/json'];
        $job = $this->post('/api/video/relay', $data, $headers)->assertCreated()->json();
        $this->post('/api/video/relay', $data, $headers)->assertOk()->assertJsonPath('id', $job['id']);
        $this->assertDatabaseCount('video_generations', 1);
        $this->getJson('/api/video/relay/'.$job['id'], ['Authorization' => 'Bearer another'])->assertNotFound();
        $this->postJson('/api/video/worker/claim', ['worker_id' => 'pc', 'engines' => ['fastvideo_h3' => 1]], $headers)->assertUnauthorized();
        config(['video.mode' => 'relay']);
        $this->post('/api/video/relay', $data, $headers)->assertConflict();
    }

    public function test_local_relay_downloads_verified_result_without_reimporting(): void
    {
        config(['video.mode' => 'relay', 'video.relay_token' => 'local', 'video.hub_url' => 'https://hub.example']);
        $job = $this->queued();
        $this->assertSame('forwarding', $job->status);
        $remoteId = (string) Str::uuid();
        $bytes = pack('N', 24).'ftypisom'.str_repeat("\0", 32);
        Http::fake([
            'https://hub.example/api/video/relay' => Http::response(['id' => $remoteId]),
            'https://hub.example/api/video/relay/'.$remoteId => Http::response(['status' => 'completed', 'progress' => 100, 'output_sha256' => hash('sha256', $bytes)]),
            'https://hub.example/api/video/relay/'.$remoteId.'/file' => Http::response($bytes),
        ]);
        app(VideoRelay::class)->sync($job);
        $this->assertSame('completed', $job->fresh()->status, $job->fresh()->sync_error ?? '');
        Storage::disk('local')->assertExists($job->fresh()->output_path);
        app(VideoRelay::class)->sync($job);
        Http::assertSentCount(3);
    }

    public function test_chat_video_operation_only_prepares_a_draft(): void
    {
        $review = app(CompanionChanges::class)->prepare($this->story, ['changes' => [['scope' => 'video', 'fields' => $this->fields]]]);
        $this->assertSame('video', $review['items'][0]['scope']);
        $this->assertDatabaseCount('video_generations', 0);
        $job = app(VideoDrafts::class)->save($this->story, $review['items'][0]['after']);
        $this->assertSame('draft', $job->status);
    }

    public function test_failed_relay_request_reuses_the_import_identity_and_reports_error(): void
    {
        config(['video.mode' => 'relay', 'video.relay_token' => 'local', 'video.hub_url' => 'https://hub.example']);
        $job = $this->queued();
        $remoteId = (string) Str::uuid();
        $importIds = [];
        Http::fake(function ($request) use (&$importIds, $job, $remoteId) {
            if ($request->method() === 'POST') {
                $importIds[] = str_contains($request->body(), $job->id);

                return count($importIds) === 1
                    ? Http::response(['message' => 'Temporary failure'], 503)
                    : Http::response(['id' => $remoteId]);
            }

            return Http::response(['status' => 'queued', 'progress' => 0]);
        });
        app(VideoRelay::class)->sync($job);
        $this->assertSame('Temporary failure', $job->fresh()->sync_error);
        $this->assertSame('forwarding', $job->fresh()->status);
        app(VideoRelay::class)->sync($job);
        $this->assertSame($remoteId, $job->fresh()->remote_id);
        $this->assertNull($job->fresh()->sync_error);
        $this->assertSame([true, true], $importIds);
        // Deterministic named IDs must not inherit unique-job locks from earlier test databases.
        config(['video.mode' => 'hub', 'cache.stores.file.driver' => 'array']);
        app(VideoRelay::class)->sync($job);
        Http::assertSentCount(3);
    }

    public function test_rejected_relay_import_stops_until_explicit_retry(): void
    {
        config(['video.mode'=>'relay','video.relay_token'=>'local','video.hub_url'=>'https://hub.example']);
        $job=$this->queued();
        Http::fake(['*'=>Http::response(['message'=>'The parameters field must be an array.'],422)]);
        app(VideoRelay::class)->sync($job);
        $this->assertSame('draft',$job->fresh()->status);
        $this->assertNull($job->fresh()->queued_at);
        $this->assertSame('The parameters field must be an array.',$job->fresh()->sync_error);
        app(VideoRelay::class)->sync($job);
        Http::assertSentCount(1);
        app(VideoDrafts::class)->queue($job->fresh());
        $this->assertSame('forwarding',$job->fresh()->status);
        $this->assertNull($job->fresh()->sync_error);
        $this->assertDatabaseCount('video_generations',1);
    }

    public function test_invalid_upload_and_engine_version_do_not_complete_or_claim_job(): void
    {
        $this->token('worker', 'gpu');
        $job = $this->queued();
        $headers = ['Authorization' => 'Bearer gpu', 'Accept' => 'application/json'];
        $this->postJson('/api/video/worker/claim', ['worker_id' => 'pc', 'engines' => ['fastvideo_h3' => 2]], $headers)->assertNoContent();
        $claim = $this->postJson('/api/video/worker/claim', ['worker_id' => 'pc', 'engines' => ['fastvideo_h3' => 1]], $headers)->json();
        $headers['X-Video-Claim'] = $claim['claim_key'];
        $bytes = 'This is not a video';
        $this->post('/api/video/worker/'.$job->id.'/complete', [
            'video' => UploadedFile::fake()->createWithContent('bad.mp4', $bytes), 'sha256' => hash('sha256', $bytes),
        ], $headers)->assertUnprocessable();
        $this->assertSame('claimed', $job->fresh()->status);
        $this->assertNull($job->fresh()->output_path);
    }
}

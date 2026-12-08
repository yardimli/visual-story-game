<?php

namespace Tests\Feature;

use App\Models\Story;
use App\Models\StoryCharacter;
use App\Models\User;
use App\Services\NamedIdConversion;
use App\Services\NamedIds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class NamedIdsTest extends TestCase
{
    use RefreshDatabase;

    public function test_prefixes_are_ascii_truncated_and_counters_do_not_wrap(): void
    {
        $this->assertSame('oyvind_korhonen-001', NamedIds::next('Øyvind Korhonen'));
        $this->assertSame('oyvind_korhonen-002', NamedIds::next('Øyvind Korhonen'));
        $this->assertSame('a_very_long_characte-001', NamedIds::next('A very long character name'));
        $this->assertSame('my_story-001', NamedIds::next('', 'My story'));
        DB::table('named_id_counters')->insert(['prefix' => 'overflow', 'highest_number' => 999]);
        $this->assertSame('overflow-1000', NamedIds::next('overflow'));
        $this->assertTrue(NamedIds::valid((string) Str::uuid()));
        $this->assertFalse(NamedIds::valid('../bad-001'));
    }

    public function test_allocator_api_checks_story_ownership_and_returns_committed_ids(): void
    {
        $owner = User::factory()->create();
        $story = Story::create(['user_id' => $owner->id, 'title' => 'My story', 'premise' => 'Test']);
        $this->actingAs($owner)->postJson(route('named-ids.store'), ['story_id' => $story->id, 'text' => 'Hall'])->assertOk()->assertJson(['id' => 'hall-001']);
        $this->postJson(route('named-ids.store'), ['story_id' => $story->id])->assertOk()->assertJson(['id' => 'my_story-001']);
        $this->actingAs(User::factory()->create())->postJson(route('named-ids.store'), ['story_id' => $story->id, 'text' => 'Hall'])->assertNotFound();
        $this->assertSame('hall-002', NamedIds::next('Hall'));
    }

    public function test_filenames_skip_existing_files(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('stories/1/face-001.png', 'original');
        $this->assertSame('stories/1/face-002.png', NamedIds::path('stories/1', 'Face', 'png'));
        $this->assertSame('original', Storage::disk('local')->get('stories/1/face-001.png'));
    }

    public function test_conversion_preserves_references_media_and_plain_text_and_can_restore(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $story = Story::create(['user_id' => $user->id, 'title' => 'Test story', 'premise' => 'on']);
        $character = StoryCharacter::create(['id' => (string) Str::uuid(), 'story_id' => $story->id, 'name' => 'Mira', 'views' => []]);
        $scene = (string) Str::uuid();
        $area = (string) Str::uuid();
        $frame = (string) Str::uuid();
        $file = (string) Str::uuid();
        $path = 'stories/'.$story->id.'/'.$file.'.png';
        Storage::disk('local')->put($path, 'image-bytes');
        $asset = $story->assets()->create(['name' => 'Mira smile', 'path' => $path, 'mime' => 'image/png', 'bytes' => 11, 'role' => 'character']);
        $doc = ['visuals' => [['id' => $scene, 'name' => 'Meeting room', 'kind' => 'scene', 'scene_type' => 'dialog', 'asset_id' => $asset->id, 'hotspots' => [['id' => $area, 'label' => 'Mira', 'character_id' => $character->id, 'overlay_asset_id' => $asset->id]], 'dialog_frames' => [['id' => $frame, 'character_id' => $character->id, 'text' => 'on', 'scene_people' => [['area_id' => $area, 'asset_id' => $asset->id]]]], 'skip_rules' => [['id' => (string) Str::uuid(), 'object_ids' => [], 'flag_conditions' => [['key' => 'on', 'value' => true]]]]]]];
        $story->update(['game_flags' => [['key' => 'on', 'label' => 'Door open', 'initial' => false]]]);
        $page = $story->pages()->create(['position' => 1, 'title' => 'Start', 'visual_document' => $doc]);
        $converter = app(NamedIdConversion::class);
        $plan = $converter->plan();
        $this->assertSame(0, DB::table('named_id_counters')->count());
        $this->assertSame($doc, $page->fresh()->visual_document);
        $converter->apply($plan);
        $saved = $page->fresh()->visual_document['visuals'][0];
        $this->assertStringStartsWith('meeting_room-', $saved['id']);
        $this->assertSame($saved['hotspots'][0]['id'], $saved['dialog_frames'][0]['scene_people'][0]['area_id']);
        $this->assertTrue(StoryCharacter::whereKey($saved['hotspots'][0]['character_id'])->exists());
        $this->assertSame('on', $saved['dialog_frames'][0]['text']);
        $this->assertSame('on', $story->fresh()->premise);
        $flag = $story->fresh()->game_flags[0]['key'];
        $this->assertStringStartsWith('door_open-', $flag);
        $this->assertSame($flag, $saved['skip_rules'][0]['flag_conditions'][0]['key']);
        $newPath = $asset->fresh()->path;
        $this->assertStringContainsString('mira_smile-', $newPath);
        $this->assertSame('image-bytes', Storage::disk('local')->get($newPath));
        $this->assertFalse(Storage::disk('local')->exists($path));
        $again = $converter->plan();
        $this->assertSame([], $again['changes']);
        $this->assertSame([], $again['files']);
        $converter->apply($plan, true);
        $this->assertSame($doc, $page->fresh()->visual_document);
        $this->assertSame('image-bytes', Storage::disk('local')->get($path));
        $this->assertTrue(StoryCharacter::whereKey($character->id)->exists());
    }

    public function test_conversion_handles_empty_uuid_folders_and_preserves_json_object_shapes(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $story = Story::create(['user_id' => $owner->id, 'title' => 'Story', 'premise' => 'Test']);
        $id = (string) Str::uuid();
        $folder = 'stories/'.$story->id.'/'.$id;
        Storage::disk('local')->makeDirectory($folder.'/nested');
        $page = $story->pages()->create(['position' => 1, 'title' => 'Page']);
        DB::table('story_pages')->where('id', $page->id)->update(['visual_document' => json_encode(['visuals' => [['id' => $id, 'name' => 'Room', 'settings' => (object) [], 'hotspots' => []]]])]);
        $service = app(NamedIdConversion::class);
        $plan = $service->plan();
        $service->apply($plan);
        $raw = json_decode(DB::table('story_pages')->where('id', $page->id)->value('visual_document'));
        $this->assertInstanceOf(\stdClass::class, $raw->visuals[0]->settings);
        $this->assertIsArray($raw->visuals[0]->hotspots);
        $this->assertFalse(Storage::disk('local')->directoryExists($folder));
        $this->assertTrue(Storage::disk('local')->directoryExists($plan['directories'][$folder].'/nested'));
        $service->apply($plan, true);
        $this->assertTrue(Storage::disk('local')->directoryExists($folder.'/nested'));
    }

    public function test_conversion_does_not_overwrite_or_update_database_if_file_copy_fails(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('stories/1/old.png', 'old');
        Storage::disk('local')->put('stories/1/new-001.png', 'existing');
        $this->expectException(\RuntimeException::class);
        app(NamedIdConversion::class)->apply(['files' => ['stories/1/old.png' => 'stories/1/new-001.png'], 'changes' => [], 'counters' => []]);
    }
}

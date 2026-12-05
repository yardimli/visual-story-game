<?php
namespace Tests\Feature;

use App\Models\{User, Story};
use App\Services\ImageStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImageStorageTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_story_directories_are_prepared_and_probes_removed(): void
    {
        Storage::fake('local');
        $mask=umask();
        $this->assertSame('stories/123/generated',app(ImageStorage::class)->prepare(123));
        $this->assertTrue(Storage::disk('local')->directoryExists('stories/123/generated'));
        $this->assertSame([],Storage::disk('local')->allFiles());
        $this->assertSame($mask,umask());
    }

    public function test_existing_shared_directories_do_not_trigger_flysystem_chmod(): void
    {
        $disk=Storage::fake('local');
        $disk->makeDirectory('stories/123/generated');
        // Reproduce an adapter that rejects mkdir/visibility changes, as it does
        // for directories owned by ubuntu when PHP runs as www-data.
        $shared=\Mockery::mock($disk);
        $shared->shouldNotReceive('makeDirectory');
        $shared->shouldNotReceive('setVisibility');
        Storage::shouldReceive('disk')->with('local')->andReturn($shared);
        $this->assertSame('stories/123/generated',app(ImageStorage::class)->prepare(123));
        $this->assertSame([], $disk->allFiles());
    }

    public function test_new_story_under_shared_parent_does_not_chmod_the_parent(): void
    {
        $disk=Storage::fake('local');$disk->makeDirectory('stories');
        $shared=\Mockery::mock($disk);
        $shared->shouldNotReceive('makeDirectory');
        $shared->shouldNotReceive('setVisibility');
        Storage::shouldReceive('disk')->with('local')->andReturn($shared);
        $this->assertSame('stories/123/generated',app(ImageStorage::class)->prepare(123));
        $this->assertTrue($disk->directoryExists('stories/123/generated'));
        $this->assertSame([], $disk->allFiles());
    }

    public function test_a_file_blocking_the_directory_produces_actionable_error(): void
    {
        Storage::fake('local');Storage::disk('local')->put('stories','blocked');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('images:check-storage 123');
        app(ImageStorage::class)->prepare(123);
    }

    public function test_diagnostic_checks_the_current_user_without_provider_calls(): void
    {
        Storage::fake('local');
        $s=Story::create(['user_id'=>User::factory()->create()->id,'title'=>'Story','premise'=>'Test']);
        $this->artisan('images:check-storage',['story'=>$s->id])->assertSuccessful();
        $this->artisan('images:check-storage',['story'=>999999])->assertFailed();
        $this->assertDatabaseCount('image_generations',0);
        $this->assertDatabaseCount('llm_requests',0);
    }

    public function test_owned_directories_remain_group_writable_under_restrictive_umask(): void
    {
        if(PHP_OS_FAMILY==='Windows')$this->markTestSkipped('POSIX permissions require Linux.');
        Storage::fake('local');$mask=umask(0077);
        try {
            app(ImageStorage::class)->prepare(123);
            foreach(['stories','stories/123','stories/123/generated'] as $path) {
                clearstatcache();
                $this->assertSame(02770,fileperms(Storage::disk('local')->path($path)) & 07777);
            }
            $this->assertSame(0077,umask());
        } finally {umask($mask);}
    }
}

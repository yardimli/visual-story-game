<?php
namespace Tests\Feature;

use App\Models\{User,Story,Asset,ImageGeneration,AudioGeneration,StorySound,VideoGeneration};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class UniqueMediaNamesTest extends TestCase
{
    use RefreshDatabase;

    private function story(): Story { return Story::create(['user_id'=>User::factory()->create()->id,'title'=>'Test','premise'=>'Test']); }
    private function asset(Story $s, string $name): Asset { return $s->assets()->create(['name'=>$name,'path'=>'unchanged.png','mime'=>'image/png','bytes'=>1,'role'=>'scene']); }

    public function test_names_are_unique_on_creation_rename_and_versions_but_scoped_to_story(): void
    {
        $s=$this->story();$other=$this->story();
        $a=$this->asset($s,'Forest');$b=$this->asset($s,'Forest');$c=$this->asset($s,'Forest-2');
        $this->assertSame('Forest-2',$b->name);$this->assertSame('Forest-3',$c->name);
        $this->assertSame('Forest',$this->asset($other,'Forest')->name);
        $a->update(['name'=>'Forest','custom_name'=>'Forest-2']);$this->assertSame('Forest-4',$a->custom_name);
        $b->update(['archived_at'=>now()]);$this->assertSame('Forest-2',$b->name);
        $page=$s->pages()->create(['position'=>1,'title'=>'Page']);
        $image=['user_id'=>$s->user_id,'story_id'=>$s->id,'story_page_id'=>$page->id,'visual_id'=>(string)Str::uuid(),'name'=>'View','kind'=>'scene','payload'=>[],'references'=>[],'pricing'=>[]];
        ImageGeneration::create($image+['request_key'=>(string)Str::uuid()]);
        $this->assertSame('View-2',ImageGeneration::create($image+['request_key'=>(string)Str::uuid()])->name);
        $audio=['story_id'=>$s->id,'name'=>'Bird','prompt'=>'Bird','seconds'=>1];
        AudioGeneration::create($audio+['request_key'=>(string)Str::uuid()]);
        $this->assertSame('Bird-2',AudioGeneration::create($audio+['request_key'=>(string)Str::uuid()])->name);
        $sound=['story_id'=>$s->id,'name'=>'Sound','provider'=>'upload','path'=>'same.mp3','mime'=>'audio/mpeg'];
        StorySound::create($sound);$this->assertSame('Sound-2',StorySound::create($sound)->name);
        $video=['story_id'=>$s->id,'user_id'=>$s->user_id,'name'=>'Clip','prompt'=>'Move','engine'=>'test','engine_version'=>1,'parameters'=>[],'seed'=>1];
        VideoGeneration::create($video);$this->assertSame('Clip-2',VideoGeneration::create($video)->name);
    }

    public function test_cleanup_is_dry_runnable_idempotent_and_preserves_references(): void
    {
        $s=$this->story();$other=$this->story();
        $a=$this->asset($s,'Forest');$b=$this->asset($s,'Forest');$c=$this->asset($s,'Forest-2');
        Asset::whereKey($b->id)->update(['name'=>'Forest']);Asset::whereKey($c->id)->update(['name'=>'Forest-2']);
        $outside=$this->asset($other,'Forest');
        $doc=['visuals'=>[['asset_id'=>$b->id,'name'=>'Forest']]];
        $page=$s->pages()->create(['position'=>1,'title'=>'Page','visual_document'=>$doc]);
        $this->artisan('media:unique-names',['--dry-run'=>true])->assertSuccessful();
        $this->assertSame('Forest',$b->fresh()->name);
        $this->artisan('media:unique-names',['--story'=>$s->id])->assertSuccessful();
        $this->assertSame('Forest',$a->fresh()->name);$this->assertSame('Forest-3',$b->fresh()->name);
        $this->assertSame('Forest-2',$c->fresh()->name);$this->assertSame('Forest',$outside->fresh()->name);
        $this->assertSame('unchanged.png',$b->fresh()->path);$this->assertSame($doc,$page->fresh()->visual_document);
        $this->artisan('media:unique-names')->expectsOutput('0 duplicate names renamed.')->assertSuccessful();
    }
}

<?php
namespace App\Console\Commands;

use App\Models\{Story, Asset, ImageGeneration, AudioGeneration, StorySound, VideoGeneration};
use App\Services\MediaNames;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class UniqueMediaNames extends Command
{
    protected $signature = 'media:unique-names {--story= : Limit to one story ID} {--dry-run : Preview without changing data}';
    protected $description = 'Suffix duplicate media names within each story; preserve IDs, paths, and all scene references';

    public function handle(MediaNames $names): int
    {
        $changed = 0;
        Story::query()->when($this->option('story'), fn ($q, $id) => $q->whereKey($id))->orderBy('id')->chunkById(100, function ($stories) use ($names, &$changed) {
            foreach ($stories as $story) DB::transaction(function () use ($story, $names, &$changed) {
                Story::whereKey($story->id)->lockForUpdate()->firstOrFail();
                foreach ([ImageGeneration::class, AudioGeneration::class, StorySound::class, VideoGeneration::class, Asset::class] as $class) {
                    $rows = $class::where('story_id', $story->id)->orderBy('created_at')->orderBy((new $class)->getKeyName())->get();
                    if ($class === Asset::class) $rows = Asset::withGenerationNames($rows, $story->id);
                    $reserved = $rows->pluck('name')->all();
                    $seen = [];
                    foreach ($rows as $row) {
                        $old = $row->name;
                        if (!in_array($old, $seen, true)) { $seen[] = $old; continue; }
                        $new = $names->unique($old, $reserved, $class === Asset::class ? 255 : 160);
                        $reserved[] = $new;
                        $values = ['name'=>$new];
                        if ($class === Asset::class) $values['custom_name'] = $new;
                        // Never save presentation models or rewrite scene documents/file paths.
                        if (!$this->option('dry-run')) $class::whereKey($row->getKey())->toBase()->update($values);
                        $this->line('Story '.$story->id.' '.$row->getTable().' #'.$row->getKey().': '.$old.' -> '.$new);
                        $changed++;
                    }
                }
            });
        });
        $this->info($changed.' duplicate names '.($this->option('dry-run') ? 'would be renamed.' : 'renamed.'));
        return self::SUCCESS;
    }
}

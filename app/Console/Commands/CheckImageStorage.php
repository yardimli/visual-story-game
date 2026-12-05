<?php
namespace App\Console\Commands;

use App\Models\Story;
use App\Services\ImageStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class CheckImageStorage extends Command
{
    protected $signature = 'images:check-storage {story : Story ID}';
    protected $description = 'Prepare image directories and verify writes as the current OS user';

    public function handle(ImageStorage $storage): int
    {
        $story = Story::find($this->argument('story'));
        if (!$story) { $this->error('Story not found.'); return self::FAILURE; }
        if(function_exists('posix_geteuid'))$this->line('Effective user ID: '.posix_geteuid().'; group IDs: '.implode(',',posix_getgroups()));
        try {
            $directory = $storage->prepare($story->id);
            $this->info('Image storage write check passed: '.Storage::disk('local')->path($directory));
            $this->line('Run this command as both the web server user and the image queue worker user. New directories use the configured shared-group permissions; existing permissions are preserved.');
            return self::SUCCESS;
        } catch (\Throwable $error) {
            $this->error($error->getMessage());
            foreach (['', 'stories', 'stories/'.$story->id, 'stories/'.$story->id.'/generated'] as $relative) {
                $path = Storage::disk('local')->path($relative);
                $stat = @stat($path);
                $this->line($path.($stat ? sprintf(' owner=%s group=%s mode=%04o', $stat['uid'], $stat['gid'], $stat['mode'] & 07777) : ' (missing or inaccessible)'));
            }
            return self::FAILURE;
        }
    }
}

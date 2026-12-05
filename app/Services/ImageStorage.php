<?php
namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ImageStorage
{
    public function prepare(int $storyId): string
    {
        $disk = Storage::disk('local');
        $directory = 'stories/'.$storyId.'/generated';
        $probe = $directory.'/.write-check-'.Str::uuid();
        $mask = umask(0007);
        try {
            foreach (['stories', 'stories/'.$storyId, $directory] as $relative) {
                $path = $disk->path($relative);
                $created = !is_dir($path);
                if (!$disk->makeDirectory($relative)) throw new \RuntimeException('Cannot create '.$path);
                // mkdir is affected by umask. Explicitly apply the configured shared-group
                // mode to directories we own; never chmod somebody else's directories.
                if (PHP_OS_FAMILY !== 'Windows' && ($created || (function_exists('posix_geteuid') && fileowner($path) === posix_geteuid()))) {
                    if (!chmod($path, config('filesystems.disks.local.permissions.dir.private', 02770))) {
                        throw new \RuntimeException('Cannot set directory permissions for '.$path);
                    }
                }
            }
            if (!$disk->put($probe, 'ok') || !$disk->delete($probe)) throw new \RuntimeException('Storage write check failed.');
            return $directory;
        } catch (\Throwable $error) {
            throw new \RuntimeException('Image storage is not writable at '.$disk->path($directory).'. Ensure the web server and image queue worker share the storage group and have directory write access. Run php artisan images:check-storage '.$storyId.' as the queue worker user.', 0, $error);
        } finally {
            umask($mask);
        }
    }
}

<?php

namespace App\Console\Commands;

use App\Services\NamedIdConversion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class ConvertNamedIds extends Command
{
    protected $signature = 'ids:convert {--apply : Apply conversion; otherwise only report} {--restore= : Restore from a conversion journal}';

    protected $description = 'Convert game UUIDs, variable keys and media paths to named sequential IDs (dry run by default)';

    public function handle(NamedIdConversion $service): int
    {
        if (! Schema::hasTable('named_id_counters')) {
            $this->error('Run php artisan migrate first.');

            return self::FAILURE;
        }
        $lock = fopen(storage_path('app/named-id-conversion.lock'), 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $this->error('Another conversion is running.');

            return self::FAILURE;
        }
        try {
            if ($this->option('apply') || $this->option('restore')) {
                if (! app()->isDownForMaintenance()) {
                    throw new \RuntimeException('Put the application in maintenance mode (php artisan down), stop queue/video workers and cron jobs before applying.');
                }
                if (DB::table('jobs')->exists() || DB::table('failed_jobs')->exists()) {
                    throw new \RuntimeException('Drain the job queue and resolve or discard failed jobs before converting; serialized queue payloads cannot be renamed safely.');
                }
                foreach (['image_generations', 'audio_generations', 'video_generations'] as $table) {
                    if (DB::table($table)->whereNotIn('status', ['draft', 'completed', 'failed', 'cancelled'])->exists()) {
                        throw new \RuntimeException('Finish or cancel active generations before converting.');
                    }
                }
            }
            if ($path = $this->option('restore')) {
                if (! preg_match('#^named-id-backups/[a-zA-Z0-9_.-]+\.json$#D', $path)) {
                    throw new \RuntimeException('Use the journal path printed by ids:convert.');
                }
                $plan = json_decode(Storage::disk('local')->get($path), true, 512, JSON_THROW_ON_ERROR);
                if (($plan['version'] ?? null) !== 1) {
                    throw new \RuntimeException('Unsupported journal version.');
                }
                $service->apply($plan, true);
                $this->info('Restored. Counters remain reserved.');

                return self::SUCCESS;
            }
            $plan = $service->plan();
            $this->info((count($plan['mapping']) + array_sum(array_map('count', $plan['flag_mapping']))).' IDs/variables, '.count($plan['changes']).' database rows, '.count($plan['files']).' files, '.count($plan['directories']).' directories.');
            foreach (array_slice($plan['mapping'], 0, 12, true) as $old => $new) {
                $this->line($old.' -> '.$new);
            }
            if (! $this->option('apply')) {
                $this->info('Dry run only. No database or media changes. Stop writers, then run ids:convert --apply in maintenance mode.');

                return self::SUCCESS;
            }
            $path = 'named-id-backups/'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(6)).'.json';
            if (! Storage::disk('local')->put($path, json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))) {
                throw new \RuntimeException('Could not save conversion journal.');
            }
            $this->line('Recovery journal: '.$path);
            $service->apply($plan);
            $this->info('Converted. Reload all editor/player tabs before resuming work.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

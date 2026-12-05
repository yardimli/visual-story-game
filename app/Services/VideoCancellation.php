<?php

namespace App\Services;

use App\Models\VideoGeneration;
use Illuminate\Support\Facades\DB;

class VideoCancellation
{
    public function cancel(VideoGeneration $video, bool $relay = false): VideoGeneration
    {
        return DB::transaction(function () use ($video, $relay) {
            $job = VideoGeneration::whereKey($video->id)->lockForUpdate()->firstOrFail();
            if (in_array($job->status, ['cancelled', 'cancelling'])) return $job;
            abort_if(in_array($job->status, ['draft', 'completed', 'failed']), 409, 'This job is no longer active.');
            // Relay imports can be in flight even before remote_id is recorded.
            $job->update(['status' => !$relay && $job->status === 'queued' ? 'cancelled' : 'cancelling', 'error' => null]);
            return $job;
        });
    }
}

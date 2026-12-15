<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class VideoGeneration extends Model
{
 use \App\Models\Concerns\HasUniqueMediaName;
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = ['image_generation_id', 'first_path', 'last_path', 'reference_paths', 'output_path', 'claim_key', 'worker_token_id', 'origin_token_id'];

    protected $casts = [
        'output_via_cloudfront' => 'boolean', 'parameters' => 'array', 'reference_asset_ids' => 'array', 'reference_paths' => 'array', 'seed' => 'integer', 'engine_version' => 'integer',
        'archived_at' => 'datetime', 'queued_at' => 'datetime', 'started_at' => 'datetime',
        'heartbeat_at' => 'datetime', 'completed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function ($job) {
            if ($job->isDirty('status') && $job->status === 'queued') {
                $job->queued_micros = (int) (microtime(true) * 1000000);
            }
        });
        static::creating(function ($job) {
            $job->id ??= \App\Services\NamedIds::next($job->name, \App\Models\Story::find($job->story_id));
        });
    }

    public function queuePosition(): ?int
    {
        if ($this->status !== 'queued') return null;
        return 1 + self::where('status', 'queued')->where(function ($query) {
            $query->where('queued_at', '<', $this->queued_at)
                ->orWhere(fn ($q) => $q->where('queued_at', $this->queued_at)
                    ->whereRaw('(COALESCE(queued_micros,0) < ? OR (COALESCE(queued_micros,0) = ? AND id < ?))',
                        [$this->queued_micros ?? 0, $this->queued_micros ?? 0, $this->id]));
        })->count();
    }

    public function presentation(): array
    {
        return $this->toArray() + [
            'archived' => (bool) $this->archived_at,
            'first_frame_url' => $this->story_id ? ($this->first_path ? route('videos.frame', [$this->story_id, $this, 'first']) : ($this->first_asset_id ? route('assets.show', $this->first_asset_id) : null)) : null,
            'last_frame_url' => $this->story_id ? ($this->last_path ? route('videos.frame', [$this->story_id, $this, 'last']) : ($this->last_asset_id ? route('assets.show', $this->last_asset_id) : null)) : null,
            'has_last_frame' => (bool) $this->last_path,
            'reference_count' => count($this->reference_paths ?? []),
            'worker_offline' => in_array($this->status, ['claimed', 'submitting', 'running', 'uploading', 'cancelling'])
                && $this->heartbeat_at?->lt(now()->subMinutes(2)),
            'url' => $this->status === 'completed' && $this->story_id
                ? route('videos.file', [$this->story_id, $this]) : null,
        ];
    }
}

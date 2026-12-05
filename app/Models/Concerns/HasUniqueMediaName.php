<?php
namespace App\Models\Concerns;

use App\Models\Story;
use App\Services\MediaNames;
use Illuminate\Support\Facades\DB;

trait HasUniqueMediaName
{
    public function save(array $options = [])
    {
        if (!$this->story_id || ($this->exists && !$this->isDirty(['name', 'custom_name', 'story_id']))) {
            return parent::save($options);
        }
        // Serialize allocation and insertion together, including concurrent uploads/jobs.
        return DB::transaction(function () use ($options) {
            Story::whereKey($this->story_id)->lockForUpdate()->firstOrFail();
            app(MediaNames::class)->assign($this);
            return parent::save($options);
        });
    }
}

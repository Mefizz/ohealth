<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\JobStatus;
use Illuminate\Database\Eloquent\Model;
use Eloquence\Behaviours\HasCamelCasing;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EhealthLink extends Model
{
    use HasCamelCasing;

    protected $fillable = [
        'linkable_type',
        'linkable_id',
        'ehealth_job_id',
        'entity',
        'href',
        'error',
        'error_code',
        'status'
    ];

    protected $casts = [
        'error' => 'array'
    ];

    public function linkable(): MorphTo
    {
        return $this->morphTo();
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(EhealthJob::class, 'ehealth_job_id');
    }

    public function processingData(): HasMany
    {
        return $this->hasMany(EhealthRequestProcessing::class, 'ehealth_link_id');
    }

    /**
     * Set the status of the link together with the job it follows,
     * e.g. to release a submission eHealth has not accepted, so the record can be signed again.
     *
     * @param  JobStatus  $status
     * @return void
     */
    public function setStatus(JobStatus $status): void
    {
        $this->job()->update(['status' => $status->value]);
        $this->update(['status' => $status->value]);
    }
}

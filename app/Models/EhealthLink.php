<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Arr;
use App\Enums\JobStatus;
use App\Enums\MedicalEvents\ApprovalOperation;
use Eloquence\Behaviours\HasCamelCasing;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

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
        'status',
    ];

    protected $casts = [
        'error' => 'array',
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
     * Operation on an approval the link was created for, null for the other requests.
     *
     * @return ApprovalOperation|null
     */
    public function approvalOperation(): ?ApprovalOperation
    {
        return ApprovalOperation::tryFrom($this->job?->request_data['operation'] ?? '');
    }

    /**
     * Release a submission that could not be tracked; this does not confirm its remote outcome.
     *
     * @return void
     */
    public function markAsFailed(): void
    {
        $this->job()->update(['status' => JobStatus::FAILED->value]);
        $this->update(['status' => JobStatus::FAILED->value]);
    }

    /**
     * Filter the submissions the legal entity made with the scope.
     *
     * @param  Builder  $query
     * @param  LegalEntity  $legalEntity
     * @param  string  $requiredScope
     * @return Builder
     */
    #[Scope]
    protected function submittedBy(Builder $query, LegalEntity $legalEntity, string $requiredScope): Builder
    {
        return $query->whereHas('job', static fn (Builder $job): Builder => $job
            ->where('request_data->requiredScope', $requiredScope)
            ->where('request_data->legalEntityId', $legalEntity->id));
    }

    /**
     * Keep the job eHealth processes the submission with. The signed content kept until it was sent is not needed any more.
     *
     * @param  array  $response  Response with the job
     * @param  string  $href
     * @return void
     */
    public function markAsSent(array $response, string $href): void
    {
        $this->job->update([
            'request_data' => Arr::except($this->job->request_data, 'operationContext.signedContent'),
            'response_data' => $response,
        ]);
        $this->update(['href' => $href]);
    }

    /**
     * Store that eHealth processed the submission.
     *
     * @param  array  $response  Processing details of the job
     * @return void
     */
    public function markAsProcessed(array $response): void
    {
        $this->storeResult(JobStatus::PROCESSED, $response);
    }

    /**
     * Store that eHealth rejected the submission and why.
     *
     * @param  array  $response  Processing details of the job
     * @return void
     */
    public function markAsRejected(array $response): void
    {
        $error = $response['error'] ?? __('errors.ehealth.messages.request_error');

        $this->storeResult(
            JobStatus::FAILED,
            $response,
            is_array($error) ? $error : ['message' => $error],
            $response['status_code'] ?? null,
        );
    }

    /**
     * Store the result of the submission. The signed content kept until it was sent is not needed any more.
     *
     * @param  JobStatus  $status
     * @param  array  $response
     * @param  array|null  $error
     * @param  int|string|null  $errorCode
     * @return void
     */
    protected function storeResult(JobStatus $status, array $response, ?array $error = null, int|string|null $errorCode = null): void
    {
        $this->job->update([
            'status' => $status->value,
            'request_data' => Arr::except($this->job->request_data, 'operationContext.signedContent'),
            'response_data' => $response,
        ]);
        $this->update(['status' => $status->value, 'error' => $error, 'error_code' => $errorCode]);
    }
}

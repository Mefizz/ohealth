<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequest\Forms;

use App\Core\BaseForm;
use App\Enums\Person\ServiceRequestStatus;
use App\Rules\InDictionary;
use Livewire\Attributes\Locked;

class ServiceRequestCancellationForm extends BaseForm
{
    /**
     * eHealth ID of the service request being cancelled or recalled.
     *
     * @var string
     */
    #[Locked]
    public string $cancellingId = '';

    /**
     * Status the service request gets: entered in error when it is cancelled, recalled when it is no longer needed.
     *
     * @var ServiceRequestStatus
     */
    #[Locked]
    public ServiceRequestStatus $status = ServiceRequestStatus::ENTERED_IN_ERROR;

    public string $statusReason = '';

    public string $explanatoryLetter = '';

    /**
     * Rules for signing the cancellation or the recall of a service request.
     *
     * @return array
     */
    protected function rules(): array
    {
        return [
            'statusReason' => ['required', 'string', new InDictionary($this->reasonDictionary())],
            'explanatoryLetter' => ['required', 'string'],
            ...$this->signingRules(),
        ];
    }

    /**
     * Redefine field names for error messages.
     *
     * @return array
     */
    public function validationAttributes(): array
    {
        return [
            'statusReason' => __('care-plan.referral_status_reason'),
            'explanatoryLetter' => __('care-plan.referral_recall_letter'),
        ];
    }

    /**
     * Dictionary with the reasons of the selected action.
     *
     * @return string
     */
    public function reasonDictionary(): string
    {
        return $this->isRecall()
            ? 'eHealth/service_request_recall_reasons'
            : 'eHealth/service_request_cancel_reasons';
    }

    /**
     * Whether the service request is recalled as no longer needed, not cancelled as entered in error.
     *
     * @return bool
     */
    public function isRecall(): bool
    {
        return $this->status === ServiceRequestStatus::RECALLED;
    }
}

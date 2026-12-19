<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequestRequest;

use App\Dto\ServiceRequest\Model as ServiceRequestData;
use App\Livewire\ServiceRequestRequest\Forms\ServiceRequestDraftForm;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

/**
 * Creates a draft of a service request issued in a finished encounter of the patient.
 */
class EncounterServiceRequestRequestCreate extends EncounterServiceRequestRequestComponent
{
    /**
     * Fill the form from the encounter with a period of three months, which starts soon enough to sign the request in time.
     *
     * @return void
     */
    protected function initializeComponent(): void
    {
        parent::initializeComponent();

        $start = now()->addMinutes(30);

        $this->form->uuid = Str::uuid()->toString();
        $this->form->category = $this->form->performer === ''
            ? 'diagnostic_procedure'
            : ServiceRequestDraftForm::TRANSFER_OF_CARE;
        $this->form->startedAt = $start->format(config('app.date_format'));
        $this->form->startTime = $start->format('H:i');
        $this->form->endedAt = $start->copy()->addMonths(3)->format(config('app.date_format'));
        $this->form->endTime = $start->format('H:i');
        $this->form->programId = $this->defaultProgramId();
        $this->form->informWith = $this->authMethods[0]['uuid'] ?? '';
    }

    /**
     * Validate the form, keep the service request as a local draft and open its page.
     *
     * @return void
     */
    public function save(): void
    {
        $serviceRequest = $this->storeDraft();

        if ($serviceRequest !== null) {
            $this->openDraft($serviceRequest);
        }
    }

    /**
     * Store the draft and open its page, which goes on with the signing.
     *
     * @return void
     */
    public function prepareSignature(): void
    {
        $serviceRequest = $this->storeDraft();

        if ($serviceRequest !== null) {
            Session::flash(EncounterServiceRequestRequestEdit::SIGNING_SESSION_KEY . $serviceRequest->id, true);
            $this->openDraft($serviceRequest);
        }
    }

    /**
     * Store the service request mapped from the form as a new draft of the patient.
     *
     * @return ServiceRequestRequest
     */
    protected function storeServiceRequest(): ServiceRequestRequest
    {
        return Repository::serviceRequest()->save(
            objectMapper()->map($this->form, ServiceRequestData::class),
            new ServiceRequestRequest([
                'person_id' => $this->personId,
                'employee_id' => $this->requesterId,
                'division_id' => $this->divisionId,
            ]),
        );
    }

    /**
     * Program of state guarantees, or the first one when there is no such program.
     *
     * @return string
     */
    protected function defaultProgramId(): string
    {
        $program = array_find(
            $this->programs,
            static fn(array $program): bool => Str::contains($program['name'], ['державних фінансових гарантій', 'пмг'], true),
        );

        return $program['id'] ?? ($this->programs[0]['id'] ?? '');
    }

    /**
     * Open the page of the stored draft.
     *
     * @param  ServiceRequestRequest  $serviceRequest
     * @return void
     */
    protected function openDraft(ServiceRequestRequest $serviceRequest): void
    {
        Session::flash('success', __('referrals.draft_saved'));

        $this->redirectRoute('persons.encounters.referrals.edit', [
            'legalEntity' => $this->legalEntityId,
            'person' => $this->personId,
            'encounter' => $this->encounterId,
            'referral' => $serviceRequest->id,
        ], navigate: true);
    }
}

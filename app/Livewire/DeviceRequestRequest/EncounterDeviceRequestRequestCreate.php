<?php

declare(strict_types=1);

namespace App\Livewire\DeviceRequestRequest;

use App\Dto\DeviceRequest\Model as DeviceRequestData;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

/**
 * Creates a draft of a device request issued in an encounter of the patient finished today.
 */
class EncounterDeviceRequestRequestCreate extends EncounterDeviceRequestRequestComponent
{
    /**
     * Fill the form from the encounter with a period that starts soon.
     *
     * @return void
     */
    protected function initializeComponent(): void
    {
        parent::initializeComponent();

        $this->form->uuid = Str::uuid()->toString();
        $this->form->fillDefaultPeriod();
        $this->chooseAuthMethod();
    }

    /**
     * Validate the form, keep the request as a local draft and open its page.
     *
     * @return void
     */
    public function save(): void
    {
        $request = $this->storeDraft();

        if ($request !== null) {
            $this->openDraft($request);
        }
    }

    /**
     * Store the draft and open its page, which goes on with the signing.
     *
     * @return void
     */
    public function prepareSignature(): void
    {
        $request = $this->storeDraft();

        if ($request !== null) {
            Session::flash(DeviceRequestRequestEdit::SIGNING_SESSION_KEY . $request->id, true);
            $this->openDraft($request);
        }
    }

    /**
     * Store the request mapped from the form as a new draft of the patient.
     *
     * @return DeviceRequestRequest
     */
    protected function storeDeviceRequest(): DeviceRequestRequest
    {
        return Repository::deviceRequest()->save(
            objectMapper()->map($this->form, DeviceRequestData::class),
            new DeviceRequestRequest([
                'person_id' => $this->personId,
                'employee_id' => $this->requesterId,
                'division_id' => $this->divisionId,
            ]),
        );
    }

    /**
     * Open the page of the stored draft.
     *
     * @param  DeviceRequestRequest  $request
     * @return void
     */
    protected function openDraft(DeviceRequestRequest $request): void
    {
        Session::flash('success', __('device-requests.messages.draft_saved'));

        $this->redirectRoute('persons.device-requests.edit', [
            'legalEntity' => $this->legalEntityId,
            'person' => $this->personId,
            'deviceRequest' => $request->uuid,
        ], navigate: true);
    }
}

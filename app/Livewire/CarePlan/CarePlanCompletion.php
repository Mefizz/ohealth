<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Dto\CarePlan\EhealthComplete as EhealthCompleteData;
use App\Enums\CarePlanStatus;
use App\Livewire\CarePlan\Forms\CarePlanCompletionForm;
use App\Models\CarePlan;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;

/**
 * Completion of a care plan, which eHealth accepts without a signature.
 */
class CarePlanCompletion extends CarePlanStatusComponent
{
    public CarePlanCompletionForm $form;

    public bool $showCompletionModal = false;

    /**
     * Reasons of the completion, descriptions keyed by codes.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function reasons(): array
    {
        return dictionary()->basics()->byName(CarePlanCompletionForm::REASON_DICTIONARY)->asCodeDescription()->all();
    }

    /**
     * Open the completion modal.
     *
     * @return void
     */
    #[On('complete-care-plan')]
    public function open(): void
    {
        $this->form->reset('statusReason');
        $this->resetValidation();
        $this->showCompletionModal = true;
    }

    /**
     * Submit the completion with the selected reason.
     *
     * @return void
     * @throws ValidationException
     */
    public function complete(): void
    {
        $this->form->validate();
        $this->showCompletionModal = false;

        $carePlan = CarePlan::completableBy(Auth::user(), legalEntity())->find($this->carePlanId);

        if ($carePlan === null) {
            $this->flashUnavailable();

            return;
        }

        $payload = objectMapper()->map($this->form, EhealthCompleteData::class)->toArray();

        $this->submitStatus(
            $carePlan,
            CarePlanStatus::COMPLETED,
            $payload['status_reason'],
            static fn(): EHealthResponse => EHealth::carePlan()->complete($carePlan->person->uuid, $carePlan->uuid, $payload),
        );
    }

    /**
     * Render the completion modal.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.care-plan.care-plan-completion');
    }
}

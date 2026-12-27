<?php

declare(strict_types=1);

namespace App\Livewire\EncounterPackage;

use App\Livewire\Person\Records\BasePatientComponent;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Repositories\MedicalEvents\Repository;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;

abstract class EncounterDocumentCreate extends BasePatientComponent
{
    use WithFileUploads;

    #[Locked]
    public int $legalEntityId;

    /**
     * Local ID of the encounter, null until it is chosen on a page opened without one.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $encounterId = null;

    #[Locked]
    public string $encounterUuid = '';

    public bool $showSignatureModal = false;

    public ?string $actionType = null;

    /**
     * Whether the page can be opened without an encounter, which the user chooses there.
     *
     * @return bool
     */
    protected function isEncounterOptional(): bool
    {
        return false;
    }

    public function mount(LegalEntity $legalEntity, ?Person $person = null, ?Preperson $preperson = null, ?Encounter $encounter = null): void
    {
        $this->legalEntityId = $legalEntity->id;
        $this->personId = $person->id;
        $this->encounterId = $encounter?->id;
        $this->encounterUuid = (string) $this->resolveEncounterModelForStandalone()?->uuid;

        parent::mount($legalEntity, $person);
    }

    /**
     * Encounter of the patient the document is issued in, null until it is chosen.
     *
     * @return Encounter|null
     */
    protected function resolveEncounterModelForStandalone(): ?Encounter
    {
        if ($this->encounterId === null) {
            return null;
        }

        return Repository::encounter()->findForStandaloneDocument($this->encounterId, $this->patient());
    }

    #[Computed]
    public function encounterUrl(): string
    {
        if ($this->encounterId === null) {
            return route('persons.referrals', ['legalEntity' => $this->legalEntityId, 'person' => $this->personId]);
        }

        return route('persons.encounters.package.show', ['legalEntity' => $this->legalEntityId, 'person' => $this->personId, 'encounter' => $this->encounterId]);
    }

    protected function returnToEncounter(): void
    {
        $this->redirectRoute('persons.encounters.package.show', ['legalEntity' => $this->legalEntityId, 'person' => $this->personId, 'encounter' => $this->encounterId]);
    }
}

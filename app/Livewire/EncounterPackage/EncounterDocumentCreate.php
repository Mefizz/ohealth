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

    abstract protected function documentAbility(): string;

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
        abort_unless($person !== null && $preperson === null && ($encounter !== null || $this->isEncounterOptional()), 404);
        $this->legalEntityId = $legalEntity->id;
        $this->personId = $person->id;
        $this->encounterId = $encounter?->id;
        $this->encounterUuid = (string) $this->resolveEncounterModelForStandalone()?->uuid;

        parent::mount($legalEntity, $person);
    }

    public function hydrate(): void
    {
        $this->resolveEncounterModelForStandalone();
    }

    protected function resolveEncounterModelForStandalone(): ?Encounter
    {
        if ($this->encounterId === null) {
            return null;
        }

        $encounter = Repository::encounter()->findForStandaloneDocument($this->encounterId, $this->patient());
        $this->authorize($this->documentAbility(), [$encounter, $this->patient(), $this->legalEntityId]);

        return $encounter;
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

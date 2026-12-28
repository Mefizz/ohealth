<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Livewire\Person\Records\BasePatientComponent;
use App\Models\Declaration;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\WithPagination;

/**
 * Lists the encounters of the patient a new care plan can be based on.
 */
class CarePlanEncounterSelect extends BasePatientComponent
{
    use WithPagination;

    /**
     * Whether the user has access to all the data of the patient, not only to the records of the current legal entity.
     *
     * @return bool
     */
    #[Computed]
    public function hasPatientAccess(): bool
    {
        return Declaration::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists()
            || Approval::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists();
    }

    /**
     * Encounters with the moment they started and the name of their episode.
     *
     * @return LengthAwarePaginator
     */
    #[Computed]
    public function encounters(): LengthAwarePaginator
    {
        $encounters = Encounter::readableFor($this->patient(), $this->hasPatientAccess)
            ->basisForCarePlan($this->patient())
            ->with(['period', 'episode'])
            ->latest('ehealth_inserted_at')
            ->paginate(config('pagination.per_page'));

        $episodeNames = Episode::readableFor($this->patient(), $this->hasPatientAccess)
            ->whereIn('uuid', $encounters->pluck('episode.value'))
            ->pluck('name', 'uuid');

        return $encounters->through(static fn(Encounter $encounter): array => [
            'id' => $encounter->id,
            'startedAt' => $encounter->period?->start ?? ($encounter->ehealth_inserted_at ?? '-'),
            'episodeName' => $episodeNames[$encounter->episode->value] ?? '-',
        ]);
    }

    public function render(): View
    {
        return view('livewire.care-plan.care-plan-encounter-select');
    }
}

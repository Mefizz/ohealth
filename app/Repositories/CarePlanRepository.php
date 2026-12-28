<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Classes\eHealth\Api\Responses\Collections\CarePlanActivityGetMany;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanDetails;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanGetMany;
use App\Dto\CarePlan\Model as CarePlanData;
use App\Dto\CarePlan\ModelProcessed as CarePlanProcessedData;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Enums\JobStatus;
use App\Models\EhealthLink;
use App\Models\CarePlanActivity;
use App\Enums\CarePlanStatus;
use App\Enums\ResourceType;
use App\Models\CarePlan;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use Illuminate\Database\Eloquent\Collection;
use App\Models\Employee\Employee;
use App\Enums\Person\EncounterStatus;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Condition;
use App\Models\Person\Person;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Illuminate\Support\Str;
use Throwable;
use Carbon\CarbonImmutable;
use App\Repositories\MedicalEvents\BaseRepository as MedicalEventsBaseRepository;
use App\Models\Icd10;
use App\Services\Dictionary\Collections\BasicDictionaryCollection;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Observation;

class CarePlanRepository extends MedicalEventsBaseRepository
{
    public function __construct(CarePlan $model)
    {
        parent::__construct($model);
    }

    private const array FHIR_RELATIONS = ['subjectReference.type.coding', 'statusReasonConcept.coding', 'categoryConcept.coding', 'termsOfServiceConcept.coding', 'authorReference.type.coding', 'basedOn.type.coding', 'partOf.type.coding', 'encounterIdentifier.type.coding', 'careManager.type.coding', 'managingOrganization.type.coding', 'effectivePeriod', 'supportingInfoReferences.type.coding', 'contributors.type.coding'];

    private function uiRelations(): array
    {
        return [...self::FHIR_RELATIONS, 'person.names', 'author.party', 'encounter.episode', 'encounter.diagnoses.condition.type.coding', 'approvals.grantedTo.type.coding', ...array_map(static fn (string $relation): string => 'activities.'.$relation, CarePlanActivityRepository::FHIR_RELATIONS), 'activities.author.party'];
    }

    /**
     * Store a care plan mapped from the form or an eHealth response with its concepts, references and period.
     * The related records of a stored care plan are updated in place. The care plan is stored with all its details,
     * so it is marked as synced, unlike a summary from an eHealth list.
     *
     * @param  CarePlanData  $data
     * @param  CarePlan  $carePlan
     * @return CarePlan
     * @throws Throwable
     */
    public function save(CarePlanData $data, CarePlan $carePlan): CarePlan
    {
        return $this->storageTransaction(function () use ($data, $carePlan): CarePlan {
            objectMapper()->map($data, $carePlan);

            $carePlan->categoryConcept()->associate($this->syncCodeableConcept($carePlan, $data->categoryConcept, 'categoryConcept'));
            $carePlan->termsOfServiceConcept()->associate($this->syncCodeableConcept($carePlan, $data->termsOfServiceConcept, 'termsOfServiceConcept'));
            $carePlan->authorReference()->associate($this->storeReference($carePlan->authorReference, $data->authorReference));
            $carePlan->subjectReference()->associate($this->storeReference($carePlan->subjectReference, $data->subjectReference));
            $carePlan->encounterIdentifier()->associate($this->storeReference($carePlan->encounterIdentifier, $data->encounterIdentifier));
            $carePlan->managingOrganization()->associate($this->storeReference($carePlan->managingOrganization, $data->managingOrganization));
            $carePlan->basedOn()->associate($this->storeReference($carePlan->basedOn, $data->basedOn));
            $carePlan->partOf()->associate($this->storeReference($carePlan->partOf, $data->partOf));
            $carePlan->statusReasonConcept()->associate($this->syncCodeableConcept($carePlan, $data->statusReasonConcept, 'statusReasonConcept'));
            $carePlan->touch('details_synced_at');

            MedicalEventsRepository::period()->sync($carePlan, ['start' => $data->periodStart, 'end' => $data->periodEnd], 'effectivePeriod');

            $this->syncPivot($carePlan, 'supportingInfoReferences', $this->storeReferences($carePlan->supportingInfoReferences, $data->supportingInfoReferences));
            $this->syncPivot($carePlan, 'contributors', $this->storeReferences($carePlan->contributors, $data->contributors));

            return $carePlan;
        });
    }

    /**
     * Store the whole care plan returned by eHealth, linking it to the local author and encounter when they are synchronized.
     * eHealth does not keep the additional info, so the stored one is left as it is.
     *
     * @param  CarePlanDetails  $details
     * @param  int  $personId
     * @param  int  $legalEntityId
     * @return CarePlan
     * @throws Throwable
     */
    public function sync(CarePlanDetails $details, int $personId, int $legalEntityId): CarePlan
    {
        return $this->storageTransaction(function () use ($details, $personId, $legalEntityId): CarePlan {
            $data = objectMapper()->map($details, CarePlanData::class);

            $carePlan = CarePlan::wherePersonId($personId)
                ->whereLegalEntityId($legalEntityId)
                ->whereUuid($data->uuid)
                ->lockForUpdate()
                ->first() ?? new CarePlan(['person_id' => $personId, 'legal_entity_id' => $legalEntityId]);

            $data->context = $carePlan->context;

            return $this->save($data, $carePlan->fill([
                'author_id' => Employee::whereUuid($data->authorReference->identifier->value)->whereLegalEntityId($legalEntityId)->value('id'),
                'encounter_id' => Encounter::whereUuid($data->encounterIdentifier->identifier->value)->value('id'),
            ]))->unsetRelations();
        });
    }

    /**
     * Store the change of the care plan eHealth has processed without returning its details.
     *
     * @param  CarePlan  $carePlan
     * @param  CarePlanProcessedData  $data
     * @return void
     * @throws Throwable
     */
    public function storeProcessed(CarePlan $carePlan, CarePlanProcessedData $data): void
    {
        $this->storageTransaction(function () use ($carePlan, $data): void {
            $carePlan->status = $data->status ?? $carePlan->status;

            if ($data->statusReason !== null) {
                $carePlan->statusReasonConcept()->associate(
                    $this->syncCodeableConcept($carePlan, $data->statusReason, 'statusReasonConcept'),
                );
            }

            $carePlan->save();
        });
    }

    /**
     * Delete a draft, which is stored locally only, together with its draft activities.
     *
     * @param  CarePlan  $carePlan
     * @return void
     * @throws Throwable
     */
    public function deleteDraft(CarePlan $carePlan): void
    {
        $this->storageTransaction(static fn (): ?bool => $carePlan->delete());
    }

    /** Compatibility projection for the existing UI; the historical columns are not written. */
    private function present(CarePlan $plan): CarePlan
    {
        if ($plan->detailsSyncedAt === null) {
            return $plan;
        }
        $resource = $this->getResource($plan);
        [$episodes, $medicalRecords] = collect($resource['supportingInfo'])->partition(
            static fn(array $reference): bool => data_get($reference, 'identifier.type.coding.0.code') === ResourceType::EPISODE_OF_CARE->value,
        );
        $plan->forceFill([
            'category' => data_get($resource, 'category.coding.0.code', ''),
            'termsOfService' => data_get($resource, 'termsOfService.coding.0.code', ''),
            'periodStart' => data_get($resource, 'period.start'),
            'periodEnd' => data_get($resource, 'period.end'),
            'supportingInfo' => [
                'episodes' => $this->resolveEpisodeLabels(
                    $episodes->map(static fn(array $reference): array => ['uuid' => $reference['identifier']['value']])->values()->all(),
                    $plan->personId,
                ),
                'medical_records' => $medicalRecords->values()->all(),
            ],
        ]);
        $plan->syncOriginal();
        if ($plan->relationLoaded('activities')) {
            $repository = Repository::carePlanActivity();
            $plan->setRelation('activities', $plan->activities->map(fn ($activity) => $repository->presentForUi($activity)));
        }

        return $plan;
    }

    /** Display data only: keep the canonical supporting references unchanged. */
    public function resolveEpisodeLabels(array $references, int $personId): array
    {
        $episodes = Episode::wherePersonId($personId)
            ->whereIn('uuid', array_column($references, 'uuid'))->with('period')->get()->keyBy('uuid');

        return array_map(static function (array $reference) use ($episodes): array {
            $episode = $episodes->get($reference['uuid']);

            return array_replace($reference, [
                'name' => $episode?->name ?: $reference['uuid'],
                'date' => $episode?->period?->start ? CarbonImmutable::parse($episode->period->start)->format(config('app.date_format')) : '—',
            ]);
        }, $references);
    }

    public function addressConditions(CarePlan $plan): Collection
    {
        $uuids = collect($plan->addresses ?? [])->map(static function (array $address): ?string {
            $reference = $address['reference'] ?? null;

            return is_array($reference) ? data_get($reference, 'identifier.value') : (is_string($reference) ? basename($reference) : null);
        })->filter()->all();

        return Condition::wherePersonId($plan->personId)
            ->whereIn('uuid', $uuids)->with('code.coding')->get()->keyBy('uuid');
    }

    /**
     * Store the care plans of an eHealth list. A list holds only a part of the fields, so a care plan stored with all
     * its details gets only the status, and a new one is not marked as synced.
     *
     * @param  CarePlanGetMany  $carePlans
     * @param  int  $personId
     * @param  int  $legalEntityId
     * @return void
     */
    public function syncSummaries(CarePlanGetMany $carePlans, int $personId, int $legalEntityId): void
    {
        foreach ($carePlans as $summary) {
            $carePlan = CarePlan::firstOrNew([
                'person_id' => $personId,
                'legal_entity_id' => $legalEntityId,
                'uuid' => $summary->get('id'),
            ]);

            $carePlan->status = $summary->get('status');

            if ($carePlan->detailsSyncedAt === null) {
                $carePlan->title = $summary->get('title') ?? ($carePlan->title ?? $summary->get('id'));
                $carePlan->requisition = $summary->get('requisition');
            }

            $carePlan->save();
        }
    }

    /**
     * Store the whole care plan returned by eHealth together with its activities,
     * finishing the submissions whose result the returned statuses confirm.
     *
     * @param  CarePlanDetails  $details
     * @param  CarePlanActivityGetMany  $activities
     * @param  int  $personId
     * @param  int  $legalEntityId
     * @return CarePlan
     * @throws Throwable
     */
    public function syncWithActivities(CarePlanDetails $details, CarePlanActivityGetMany $activities, int $personId, int $legalEntityId): CarePlan
    {
        return $this->storageTransaction(function () use ($details, $activities, $personId, $legalEntityId): CarePlan {
            $carePlan = $this->sync($details, $personId, $legalEntityId);

            foreach ($activities as $activityDetails) {
                $activity = Repository::carePlanActivity()->sync($activityDetails, $carePlan);
                $this->reconcileSubmissionFromResource($activity, $activityDetails->all(), 'detail.status');
            }

            $this->reconcileSubmissionFromResource($carePlan, $details->all());

            return $carePlan->unsetRelations();
        });
    }

    public function getResource(int|CarePlan $id): array
    {
        $plan = $id instanceof CarePlan ? $id->loadMissing(self::FHIR_RELATIONS) : CarePlan::with(self::FHIR_RELATIONS)->findOrFail($id);
        if ($plan->detailsSyncedAt === null) {
            throw new InvalidArgumentException('Care Plan must be synchronized with its details before use.');
        }
        $resource = [
            'id' => $plan->uuid,
            'status' => $plan->status,
            'title' => $plan->title,
            'intent' => $plan->intent,
            'context' => $plan->context,
            'informWith' => $plan->informWith ? ['authMethodId' => $plan->informWith] : null,
            'statusReason' => MedicalEventsRepository::codeableConcept()->toResource($plan->statusReasonConcept),
            'description' => $plan->description,
            'note' => $plan->note,
            'addresses' => $plan->addresses ?? [],
            'requisition' => $plan->requisition,
            'period' => $plan->effectivePeriod ? MedicalEventsRepository::period()->toResource($plan->effectivePeriod) : null,
            'supportingInfo' => $plan->supportingInfoReferences->map(fn ($reference): array => MedicalEventsRepository::identifier()->toReference($reference))->all(),
            'contributor' => $plan->contributors->map(fn ($reference): array => MedicalEventsRepository::identifier()->toReference($reference))->all(),
        ];
        foreach (['category' => 'categoryConcept', 'termsOfService' => 'termsOfServiceConcept'] as $field => $relation) {
            $resource[$field] = MedicalEventsRepository::codeableConcept()->toResource($plan->{$relation});
        }
        foreach (['author' => 'authorReference', 'basedOn' => 'basedOn', 'partOf' => 'partOf', 'encounter' => 'encounterIdentifier', 'careManager' => 'careManager', 'managingOrganization' => 'managingOrganization', 'subject' => 'subjectReference'] as $field => $relation) {
            $resource[$field] = MedicalEventsRepository::identifier()->toReference($plan->{$relation});
        }

        return array_filter($resource, static fn (mixed $value): bool => $value !== null);
    }

    public function findById(int $id): ?CarePlan
    {
        $plan = CarePlan::with($this->uiRelations())->find($id);

        return $plan ? $this->present($plan) : null;
    }

    public function submissionForDisplay(int $id): array
    {
        $record = new CarePlan();
        $record->id = $id;
        $submission = $this->submissionState($record);
        $link = $submission['id'] !== null ? EhealthLink::find($submission['id']) : null;

        return [
            'plan' => $this->findById($id),
            'submission' => $submission,
            'jobId' => filled($link?->href) ? basename($link->href) : null,
        ];
    }

    public function availableGrounds(int $personId): array
    {
        // Fetch patient conditions for outcomeReference selection
        $conditions = Condition::wherePersonId($personId)->with('code.coding')->get();
        $icdDescriptions = Icd10::whereIn('code', $conditions->pluck('code.coding')->flatten()->where('system', 'eHealth/ICD10_AM/condition_codes')->pluck('code'))->pluck('description', 'code');
        $icpcDescriptions = collect();
        if ($conditions->pluck('code.coding')->flatten()->contains('system', 'eHealth/ICPC2/condition_codes')) {
            try {
                $icpcDictionary = dictionary()->basics()->firstWhere('name', 'eHealth/ICPC2/condition_codes');
                $icpcDescriptions = (new BasicDictionaryCollection($icpcDictionary['values'] ?? []))->asCodeDescription();
            } catch (InvalidArgumentException $exception) {
                Log::warning('Care plan diagnosis labels unavailable', ['exceptionType' => $exception::class]);
            }
        }
        $conditions = $conditions->map(function ($condition) use ($icdDescriptions, $icpcDescriptions): array {
            $coding = $condition->code?->coding?->first();
            $description = match ($coding?->system) {
                'eHealth/ICD10_AM/condition_codes' => $icdDescriptions[$coding->code] ?? null,
                'eHealth/ICPC2/condition_codes' => $icpcDescriptions[$coding->code] ?? null,
                default => null,
            };

            return [
                'uuid' => $condition->uuid,
                'name' => $description ?: $condition->code?->text ?: $coding?->code ?: __('care-plan.ground_name_unavailable'),
                'date' => $condition->onsetDate ? Carbon::parse($condition->onsetDate)->format('d.m.Y') : '-',
            ];
        })->toArray();

        // Fetch patient diagnostic reports for justifications (grounds)
        $reports = DiagnosticReport::wherePersonId($personId)
            ->with('code')
            ->get()->map(fn ($dr) => [
                'uuid' => $dr->uuid,
                'name' => $dr->code?->displayValue ?: $dr->code?->value ?: 'Diagnostic Report',
                'date' => $dr->issued ? Carbon::parse($dr->issued)->format('d.m.Y') : '-',
            ])->toArray();

        // Fetch patient observations for justifications (grounds)
        $observations = Observation::wherePersonId($personId)
            ->with('code.coding')->get()->map(fn ($obs) => [
                'uuid' => $obs->uuid,
                'name' => $obs->code?->text ?: 'Observation',
                'date' => $obs->issued ? Carbon::parse($obs->issued)->format('d.m.Y') : '-',
            ])->toArray();

        return compact('conditions', 'reports', 'observations');
    }

    public function findEncounter(int|string $key, ?int $personId = null): ?Encounter
    {
        $query = Encounter::with(['period', 'episode', 'diagnoses.condition']);
        $person = $personId !== null ? Person::find($personId) : null;
        if ($personId !== null) {
            if ($person === null) {
                return null;
            }
            $person->filterRecordsWithMerged($query);
        }

        $encounter = Str::isUuid((string) $key) ? $query->whereUuid($key)->first() : $query->find((int) $key);
        if ($encounter !== null && $person !== null && (int) $encounter->getAttribute('person_id') !== $person->id) {
            // Merging preserves the original owner. Resolve the same eligible, readable record as the selector.
            if (Auth::user() === null || Auth::user()->cannot('view', [$encounter, $person])
                || !$this->mergedEncounterIsEligible($encounter, $person)) {
                return null;
            }
        }

        return $encounter;
    }

    private function mergedEncounterIsEligible(Encounter $encounter, Person $person): bool
    {
        return legalEntity()?->uuid !== null
            && $encounter->status === EncounterStatus::FINISHED
            && $person->filterRecordsWithMerged(Episode::query())
                ->whereUuid($encounter->episode?->value)
                ->whereStatus('active')
                ->whereHas('managingOrganization', static fn ($query) => $query->whereValue(legalEntity()->uuid))
                ->exists();
    }

    /**
     * Exact diagnosis allowlists from the official Care Plan configuration, version 3 (2026-05-27).
     * https://e-health-ua.atlassian.net/wiki/spaces/ESOZ/pages/19626885125
     *
     * @return list<string>
     */
    public function categoryCodesForEncounter(string $uuid, int $personId): array
    {
        $addresses = $this->encounterData($uuid, $personId)['addresses'];
        $rules = json_decode(file_get_contents(resource_path('care-plan-category-conditions.json')), true, 512, JSON_THROW_ON_ERROR);
        $categories = [];
        foreach ($addresses as $address) {
            foreach ($address['coding'] ?? [] as $coding) {
                foreach ($rules[$coding['system'] ?? ''] ?? [] as $category => $codes) {
                    if (in_array($coding['code'] ?? null, $codes, true)) {
                        $categories[] = $category;
                    }
                }
            }
        }

        return array_values(array_unique($categories));
    }

    public function encounterData(string $uuid, int $personId, ?string $conditionUuid = null): array
    {
        $encounter = $this->findEncounter($uuid, $personId);
        $data = ['id' => $encounter?->id, 'addresses' => [], 'period_start' => $encounter?->period?->getRawOriginal('start')];
        $conditions = $encounter ? MedicalEventsRepository::encounter()->primaryDiagnosisConditions($encounter) : collect();
        foreach ($conditions as $condition) {
            // A merged preperson's diagnosis must retain the same original owner as its encounter.
            if ((int) $condition->prepersonId !== (int) $encounter->getAttribute('preperson_id')) {
                continue;
            }
            if ($conditionUuid && $conditionUuid !== $condition->uuid) {
                continue;
            }
            $concept = $condition?->code ? MedicalEventsRepository::codeableConcept()->toResource($condition->code) : null;
            if ($concept && !in_array($concept, $data['addresses'], true)) {
                $data['addresses'][] = $concept;
            }
        }

        return $data;
    }

    public function displayedDetails(CarePlan $plan, array $dictionaries): array
    {
        $resource = $this->getResource($plan);
        $conceptLabel = static function (?array $concept, string $dictionary) use ($dictionaries): string {
            $labels = collect($concept['coding'] ?? [])->map(
                fn (array $coding): ?string =>
                $dictionaries[$dictionary][$coding['code'] ?? ''] ?? $coding['display'] ?? null
            )->filter()->unique()->all();

            return implode(', ', $labels) ?: ($concept['text'] ?? '—');
        };
        $formatDate = static function (?string $date): string {
            if (!$date) {
                return __('care-plan.no_end_date');
            }
            $format = config('app.date_format').(str_contains($date, 'T') ? ' H:i' : '');

            return CarbonImmutable::parse($date, 'UTC')->setTimezone(config('app.timezone'))->format($format);
        };
        $encounterUuid = data_get($resource, 'encounter.identifier.value');
        $encounter = $encounterUuid ? $this->findEncounter($encounterUuid, $plan->personId) : null;
        $references = collect($resource['supportingInfo'] ?? []);
        $episodeUuids = $references->pluck('identifier.value')->filter()->all();
        $episodes = Episode::wherePersonId($plan->personId)->whereIn('uuid', $episodeUuids)->pluck('name', 'uuid');
        $diagnoses = [];
        $conditions = $this->addressConditions($plan);
        $diagnosisCodes = collect($resource['addresses'] ?? [])->flatMap(function (array $address) use ($conditions): array {
            $condition = $conditions->get(data_get($address, 'reference.identifier.value'));

            return $condition?->code ? MedicalEventsRepository::codeableConcept()->toResource($condition->code)['coding'] ?? [] : ($address['coding'] ?? []);
        })
            ->where('system', 'eHealth/ICD10_AM/condition_codes')->pluck('code')->all();
        $diagnosisNames = Icd10::whereIn('code', $diagnosisCodes)->pluck('description', 'code');
        foreach ($resource['addresses'] ?? [] as $address) {
            $condition = $conditions->get(data_get($address, 'reference.identifier.value'));
            $concept = $condition?->code ? MedicalEventsRepository::codeableConcept()->toResource($condition->code) : $address;
            foreach ($concept['coding'] ?? [] as $coding) {
                $code = $coding['code'] ?? '';
                $name = $diagnosisNames[$code] ?? $dictionaries['icpc2_codes'][$code] ?? $coding['display'] ?? $concept['text'] ?? '';
                $diagnoses[] = trim($code.($name && $name !== $code ? ' — '.$name : ''));
            }
        }

        return [
            'requisition' => $resource['requisition'] ?? '—',
            'status' => CarePlanStatus::labelFor($resource['status'] ?? null),
            'category' => $conceptLabel($resource['category'] ?? null, 'care_plan_categories'),
            'title' => $resource['title'] ?? '—',
            'period' => $formatDate(data_get($resource, 'period.start')).' — '.$formatDate(data_get($resource, 'period.end')),
            'encounter' => $encounter ? __('care-plan.encounter').' №'.$encounter->id : __('care-plan.reference_unavailable'),
            'supporting_info' => $references->map(fn (array $reference): string => $episodes->get(data_get($reference, 'identifier.value')) ?: $reference['displayValue'] ?? __('care-plan.reference_unavailable'))->all(),
            'addresses' => array_values(array_unique($diagnoses)),
            'description' => $resource['description'] ?? '—',
            'status_reason' => $conceptLabel($resource['statusReason'] ?? null, match (CarePlanStatus::fromStored($resource['status'] ?? null)) {
                CarePlanStatus::COMPLETED => 'care_plan_complete_reasons',
                default => 'care_plan_cancel_reasons',
            }),
            'note' => $resource['note'] ?? '—',
        ];
    }

    public function hasPendingSubmission(CarePlan|CarePlanActivity $record): bool
    {
        return $record->ehealthLinks()->where('status', JobStatus::PENDING->value)->exists();
    }

    /**
     * Mark the care plan or the activity as submitted before it is sent to eHealth.
     *
     * @param  CarePlan|CarePlanActivity  $record
     * @param  array  $changes
     * @param  array  $operationContext  Data the result of the submission is processed with
     * @return EhealthLink|null  Null when the previous submission is not finished yet
     * @throws Throwable
     */
    public function beginSubmission(CarePlan|CarePlanActivity $record, array $changes, array $operationContext = []): ?EhealthLink
    {
        return $this->storageTransaction(function () use ($record, $changes, $operationContext): ?EhealthLink {
            $record = $record->newQuery()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($this->hasPendingSubmission($record)) {
                return null;
            }

            return RemoteEHealthLinksProcessing::startSubmission($record, [
                'changes' => $changes,
                'resource' => $record instanceof CarePlan
                    ? ['id' => $record->uuid, 'status' => $record->status]
                    : ['id' => $record->uuid, 'detail' => ['status' => $record->status]],
                'operationContext' => $operationContext,
            ]);
        });
    }
}

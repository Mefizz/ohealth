<?php

declare(strict_types=1);

namespace App\Livewire\DeviceRequest\Forms;

use App\Enums\Person\DeviceRequestStatus;
use App\Repositories\Repository;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Form;

class DeviceRequestSearchForm extends Form
{
    /**
     * Surname of the patient the device requests are searched for.
     *
     * @var string
     */
    public string $patientSearch = '';

    /**
     * Name or UUID of the legal entity that issued the device requests.
     *
     * @var string
     */
    public string $requesterEntitySearch = '';

    public array $parameters = [
        'requester_legal_entity' => '', 'requester' => '', 'status' => '', 'code' => '', 'code_reference' => '',
        'context_episode_id' => '', 'encounter' => '', 'program' => '', 'based_on' => '', 'priority' => '', 'performer' => '',
        'authored_on_from' => '', 'authored_on_to' => '', 'occurrence_period_start_from' => '', 'occurrence_period_start_to' => '',
        'occurrence_period_end_from' => '', 'occurrence_period_end_to' => '',
    ];

    public function rules(): array
    {
        $rules = [
            'parameters.requester_legal_entity' => ['nullable', 'uuid'],
            'parameters.context_episode_id' => ['nullable', 'uuid'],
            'parameters.encounter' => ['nullable', 'uuid'],
            'parameters.program' => ['nullable', 'uuid'],
            'parameters.requester' => ['nullable', 'uuid'],
            'parameters.performer' => ['nullable', 'uuid'],
            'parameters.code_reference' => ['nullable', 'uuid'],
            'parameters.based_on' => ['nullable', 'uuid'],
            'parameters.priority' => ['nullable', 'string', 'max:100'],
            'parameters.status' => ['nullable', Rule::in([
                DeviceRequestStatus::ACTIVE->value,
                DeviceRequestStatus::COMPLETED->value,
                DeviceRequestStatus::REVOKED->value,
                DeviceRequestStatus::ENTERED_IN_ERROR->value,
            ])],
            'parameters.code' => ['nullable', 'string', 'max:100'],
        ];

        foreach (['authored_on', 'occurrence_period_start', 'occurrence_period_end'] as $date) {
            $rules['parameters.'.$date.'_from'] = ['nullable', 'date'];
            $rules['parameters.'.$date.'_to'] = ['nullable', 'date'];
            if (!empty($this->parameters[$date.'_from'])) {
                $rules['parameters.'.$date.'_to'][] = 'after_or_equal:parameters.'.$date.'_from';
            }
        }

        return $rules;
    }

    /**
     * Rules for the search of the patient.
     *
     * @return array
     */
    public function rulesForPatient(): array
    {
        return ['patientSearch' => ['required', 'string', 'min:3', 'max:100']];
    }

    /**
     * Rules for the legal entity entered by the user.
     *
     * @return array
     */
    public function rulesForRequesterEntity(): array
    {
        return ['requesterEntitySearch' => ['nullable', 'string', 'max:500', $this->validateRequesterEntity(...)]];
    }

    /**
     * Clear the filters, keeping the surname of the patient.
     *
     * @return void
     */
    public function clear(): void
    {
        $this->reset('parameters', 'requesterEntitySearch');
    }

    /**
     * UUID of the entered legal entity: empty when none is entered, null when the name does not match exactly one.
     *
     * @return string|null
     */
    public function requesterEntityUuid(): ?string
    {
        $search = trim($this->requesterEntitySearch);

        if ($search === '' || Str::isUuid($search)) {
            return $search;
        }

        $matches = array_filter(
            Repository::legalEntity()->getLegalEntitiesList(),
            static fn(array $entity): bool => mb_strtolower($entity['name']) === mb_strtolower($search),
        );

        return count($matches) === 1 ? array_first($matches)['uuid'] : null;
    }

    /**
     * Ensure the entered legal entity is one of the list.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @param  Closure  $fail
     * @return void
     */
    protected function validateRequesterEntity(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->requesterEntityUuid() === null) {
            $fail(__('device-requests.labels.choose_entity_from_list'));
        }
    }

    public function toQuery(bool $localDraft = false): array
    {
        $rules = $this->rules();
        if ($localDraft) {
            $rules['parameters.status'] = ['required', Rule::in([DeviceRequestStatus::DRAFT->value])];
        }
        $validated = $this->validate($rules);
        $filters = array_intersect_key($validated['parameters'], array_flip(array_map(
            static fn (string $field): string => substr($field, strlen('parameters.')),
            array_keys($this->rules())
        )));

        foreach (['authored_on', 'occurrence_period_start', 'occurrence_period_end'] as $date) {
            foreach (['from', 'to'] as $bound) {
                $key = $date.'_'.$bound;
                if (!empty($filters[$key])) {
                    $filters[$key] = CarbonImmutable::parse($filters[$key])->toIso8601String();
                }
            }
        }

        return array_filter($filters, static fn ($value): bool => $value !== '' && $value !== null);
    }

    /**
     * Whether the draft, which eHealth does not have, meets the filters.
     *
     * @param  array<string, mixed>  $draft
     * @return bool
     */
    public function matches(array $draft): bool
    {
        $paths = [
            'program' => 'program.identifier.value',
            'encounter' => 'encounter.identifier.value',
            'context_episode_id' => 'context.identifier.value',
            'requester_legal_entity' => 'requester_legal_entity.identifier.value',
            'code' => 'code.coding.0.code',
        ];

        return array_all(
            $paths,
            fn (string $path, string $filter): bool => $this->parameters[$filter] === ''
                || (string) data_get($draft, $path) === $this->parameters[$filter],
        );
    }
}

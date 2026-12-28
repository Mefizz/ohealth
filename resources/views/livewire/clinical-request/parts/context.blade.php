@php
    $isDisabled = $isReadonly ?? false;
@endphp

<fieldset @disabled($isDisabled) class="fieldset-card mb-6 p-4 sm:p-6">
    <legend class="legend">{{ __('referrals.request_context') }}</legend>

    @if ($this->encounters !== [] || $encounterId === null)
        <div class="form-group group mb-4">
            <label for="clinicalRequestEncounter" class="label required">{{ __('care-plan.encounter') }}</label>
            <select id="clinicalRequestEncounter" class="input-select peer w-full" wire:model.live="selectedEncounterId">
                <option value="">{{ __('forms.select') }}</option>
                @foreach ($this->encounters as $encounter)
                    <option value="{{ $encounter['id'] }}">{{ $encounter['label'] }}</option>
                @endforeach
            </select>
            @if ($this->encounters === [])
                <p class="mt-1 text-xs text-gray-500">{{ __('referrals.no_eligible_encounters') }}</p>
            @endif
            <x-input-error for="form.encounterUuid" />
        </div>
    @endif

    @can('care_plan:read')
        <label class="flex items-center gap-2 text-sm text-gray-900 dark:text-white">
            <input type="checkbox" class="default-checkbox" wire:model.live="isInCarePlan" />
            {{ __('referrals.create_in_care_plan') }}
        </label>
    @endcan

    @if ($isInCarePlan)
        <div class="mt-4 grid grid-cols-1 gap-6 md:grid-cols-2">
            <div class="form-group group">
                <label for="clinicalRequestCarePlan" class="label required">{{ __('care-plan.care_plan') }}</label>
                <select id="clinicalRequestCarePlan" class="input-select peer w-full" wire:model.live="carePlanId">
                    <option value="">{{ __('forms.select') }}</option>
                    @foreach ($this->carePlans as $carePlan)
                        <option value="{{ $carePlan['id'] }}">{{ $carePlan['label'] }}</option>
                    @endforeach
                </select>
                @if ($this->carePlans === [])
                    <p class="mt-1 text-xs text-gray-500">{{ __('referrals.no_eligible_care_plans') }}</p>
                @endif
            </div>

            <div class="form-group group">
                <label for="clinicalRequestActivity" class="label required">{{ __('referrals.care_plan_activity') }}</label>
                <select
                    id="clinicalRequestActivity"
                    class="input-select peer w-full"
                    wire:model.live="activityId"
                    @disabled($carePlanId === '')
                >
                    <option value="">{{ __('forms.select') }}</option>
                    @if ($this->isNewActivityAllowed)
                        <option value="{{ $this::NEW_ACTIVITY }}">{{ __('referrals.new_activity') }}</option>
                    @endif
                    @foreach ($this->activities as $activity)
                        <option value="{{ $activity['id'] }}">{{ $activity['label'] }}</option>
                    @endforeach
                </select>
                @if ($activityId === $this::NEW_ACTIVITY)
                    <p class="mt-1 text-xs text-gray-500">{{ __('referrals.new_activity_hint') }}</p>
                @elseif ($carePlanId !== '' && $this->activities === [])
                    <p class="mt-1 text-xs text-gray-500">{{ __('referrals.no_eligible_activities') }}</p>
                @endif
                @if ($remainingQuantity !== null)
                    <p class="mt-1 text-xs text-gray-500">
                        {{ __('care-plan.referral_remaining_quantity', ['quantity' => $remainingQuantity]) }}
                    </p>
                @endif
            </div>
        </div>
    @endif
</fieldset>

@use(App\Models\MedicalEvents\Sql\ServiceRequestRequest)

<div id="referral-section">
    @if ($hasStoredReferral)
        <livewire:service-request.encounter-service-request
            :person-id="$personId"
            :encounter-id="$encounterId"
            :key="'encounter-service-request-' . $encounterId"
        />
    @elseif ($incomingReferral !== null)
        @include('livewire.encounter-package.parts.incoming-referral-card')
    @else
    <div
        x-data="{
            isReferralAvailable: false,
            referralType: $wire.entangle('form.encounter.referralType'),
        }"
        x-init="
            isReferralAvailable = referralType !== '';
            $watch('isReferralAvailable', (value) => {
                if (! value) referralType = '';
            });
        "
    >
        <div class="mt-2 mb-8">
            <div class="form-group group">
                <input
                    x-model="isReferralAvailable"
                    type="checkbox"
                    name="isReferralAvailable"
                    id="isReferralAvailable"
                    class="default-checkbox mb-1"
                />
                <label class="default-p font-medium" for="isReferralAvailable">
                    {{ __('encounters.referral_available') }}
                </label>
            </div>
        </div>

        <div x-show="isReferralAvailable" x-transition x-cloak>
            <div class="form-row-2 mb-10">
                <div class="form-group group">
                    <select x-model="referralType" id="referralType" class="input-select peer">
                        <option value="" selected>{{ __('forms.select') }}</option>
                        @if ($personId !== null)
                            <option value="electronic">{{ __('encounters.electronic_referral') }}</option>
                        @endif
                        <option value="paper">{{ __('encounters.paper_referral') }}</option>
                    </select>
                    <label for="referralType" class="label"> {{ __('encounters.referral_type') }} </label>
                </div>
            </div>

            @if ($personId !== null)
                <div x-show="referralType === 'electronic'" x-cloak>
                    @can('select', ServiceRequestRequest::class)
                        <livewire:service-request.service-request-selection
                            wire:model="form.encounter.referralNumber"
                            :person-id="$personId"
                            :key="'service-request-selection-' . $personId"
                        />
                    @else
                        <p class="text-error">{{ __('service-requests.policy.use') }}</p>
                    @endcan

                    @error('form.encounter.referralNumber')
                        <p class="text-error">{{ $message }}</p>
                    @enderror
                </div>
            @endif

            <template x-if="referralType === 'paper'">
                <div class="space-y-8">
                    <div class="form-row-2">
                        <div class="form-group group">
                            <div class="relative">
                                <input
                                    wire:model="form.encounter.paperReferral.requisition"
                                    type="text"
                                    id="paperReferralNumber"
                                    class="input pr-7! peer @error('form.encounter.paperReferral.requisition') input-error @enderror"
                                    placeholder=" "
                                />
                                <label for="paperReferralNumber" class="label" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('encounters.referral_number') }}
                                </label>
                                <div class="absolute inset-y-0 end-0 flex items-center">
                                    <button
                                        type="button"
                                        @click="$wire.set('form.encounter.paperReferral.requisition', '')"
                                        class="text-gray-400 hover:text-gray-600"
                                    >
                                        @icon('close', 'w-4 h-4')
                                    </button>
                                </div>
                            </div>
                            @error('form.encounter.paperReferral.requisition')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="form-group group">
                            <div class="relative">
                                <input
                                    wire:model="form.encounter.paperReferral.requesterEmployeeName"
                                    type="text"
                                    id="paperReferralAuthor"
                                    class="input pr-7! peer @error('form.encounter.paperReferral.requesterEmployeeName') input-error @enderror"
                                    placeholder=" "
                                    required
                                />
                                <label for="paperReferralAuthor" class="label required" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('encounters.paper_referral_author') }}
                                </label>
                                <div class="absolute inset-y-0 end-0 flex items-center">
                                    <button
                                        type="button"
                                        @click="$wire.set('form.encounter.paperReferral.requesterEmployeeName', '')"
                                        class="text-gray-400 hover:text-gray-600"
                                    >
                                        @icon('close', 'w-4 h-4')
                                    </button>
                                </div>
                            </div>
                            @error('form.encounter.paperReferral.requesterEmployeeName')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div class="form-row-2">
                        <div class="form-group group">
                            <div class="relative">
                                <input
                                    wire:model="form.encounter.paperReferral.requesterLegalEntityEdrpou"
                                    type="text"
                                    id="paperReferralEdrpou"
                                    class="input pr-7! peer @error('form.encounter.paperReferral.requesterLegalEntityEdrpou') input-error @enderror"
                                    placeholder=" "
                                    required
                                />
                                <label for="paperReferralEdrpou" class="label required" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('encounters.paper_referral_edrpou_short') }}
                                </label>
                                <div class="absolute inset-y-0 end-0 flex items-center">
                                    <button
                                        type="button"
                                        @click="
                                            $wire.set('form.encounter.paperReferral.requesterLegalEntityEdrpou', '')
                                        "
                                        class="text-gray-400 hover:text-gray-600"
                                    >
                                        @icon('close', 'w-4 h-4')
                                    </button>
                                </div>
                            </div>
                            @error('form.encounter.paperReferral.requesterLegalEntityEdrpou')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="form-group group">
                            <div class="relative">
                                <input
                                    wire:model="form.encounter.paperReferral.requesterLegalEntityName"
                                    type="text"
                                    id="paperReferralInstitutionName"
                                    class="input pr-7! peer @error('form.encounter.paperReferral.requesterLegalEntityName') input-error @enderror"
                                    placeholder=" "
                                />
                                <label for="paperReferralInstitutionName" class="label" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('encounters.paper_referral_institution_short') }}
                                </label>
                                <div class="absolute inset-y-0 end-0 flex items-center">
                                    <button
                                        type="button"
                                        @click="$wire.set('form.encounter.paperReferral.requesterLegalEntityName', '')"
                                        class="text-gray-400 hover:text-gray-600"
                                    >
                                        @icon('close', 'w-4 h-4')
                                    </button>
                                </div>
                            </div>
                            @error('form.encounter.paperReferral.requesterLegalEntityName')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div class="form-row-2">
                        <div class="form-group group">
                            <x-forms.date
                                wire:model="form.encounter.paperReferral.serviceRequestDate"
                                id="paperReferralDate"
                                required
                                :label="__('encounters.paper_referral_date')"
                                error="form.encounter.paperReferral.serviceRequestDate"
                            />
                        </div>

                        <div class="form-group group">
                            <div class="relative">
                                <input
                                    wire:model="form.encounter.paperReferral.note"
                                    type="text"
                                    id="paperReferralNotes"
                                    class="input pr-7! peer @error('form.encounter.paperReferral.note') input-error @enderror"
                                    placeholder=" "
                                />
                                <label for="paperReferralNotes" class="label" title="{{ __('ehealth-marking.label') }}">
                                    {{ __('encounters.paper_referral_notes') }}
                                </label>
                                <div class="absolute inset-y-0 end-0 flex items-center">
                                    <button
                                        type="button"
                                        @click="$wire.set('form.encounter.paperReferral.note', '')"
                                        class="text-gray-400 hover:text-gray-600"
                                    >
                                        @icon('close', 'w-4 h-4')
                                    </button>
                                </div>
                            </div>
                            @error('form.encounter.paperReferral.note')
                                <p class="text-error">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                </div>
            </template>
        </div>
    </div>
    @endif
</div>

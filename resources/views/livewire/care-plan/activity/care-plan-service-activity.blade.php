<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    <x-dialog-drawer
        id="care-plan-service-activity-drawer"
        x-model="$wire.showDrawer"
        maxWidth="4/5"
        zIndex="40"
        overlayWidth="100%"
        onCloseClick="$wire.showDrawer = false"
    >
        <x-slot name="title">
            <x-ehealth-marker />
            {{ $activityId === null ? __('care-plan.new_service_prescription') : __('care-plan.edit_service_prescription') }}
        </x-slot>

        @if ($showDrawer)
            <form wire:submit="save">
                <fieldset class="fieldset">
                    <legend class="legend">{{ __('care-plan.main_data') }}</legend>
                    <div class="form-row-2">
                        <div class="form-group group">
                            <label for="care-plan-service-activity-service" class="label required">{{ __('care-plan.service') }}</label>
                            <button
                                type="button"
                                id="care-plan-service-activity-service"
                                class="input-select peer w-full text-left"
                                wire:click="$set('showCatalog', true)"
                            >
                                {{ $serviceName === '' ? __('care-plan.select_service') : $serviceName }}
                            </button>
                            <x-input-error for="form.productId" />
                        </div>
                        <div class="form-group group">
                            <label for="care-plan-service-activity-program" class="label">{{ __('care-plan.program') }}</label>
                            <select id="care-plan-service-activity-program" class="input-select peer" wire:model.live="form.programId">
                                <option value="">{{ __('forms.select') }}</option>
                                @foreach ($this->programs as $programId => $programName)
                                    <option value="{{ $programId }}" wire:key="care-plan-service-activity-program-{{ $programId }}">
                                        {{ $programName }}
                                    </option>
                                @endforeach
                            </select>
                            <x-input-error for="form.programId" />
                        </div>
                    </div>
                    <div class="form-row-3">
                        <div class="form-group group">
                            <label for="care-plan-service-activity-quantity" class="label @if ($form->programId !== '') required @endif">
                                {{ __('care-plan.quantity') }}
                            </label>
                            <div class="flex gap-2">
                                <input
                                    type="number"
                                    id="care-plan-service-activity-quantity"
                                    min="1"
                                    step="1"
                                    class="input peer w-full"
                                    wire:model="form.quantity"
                                />
                                <select
                                    aria-label="{{ __('care-plan.activity_fields.quantity_unit') }}"
                                    class="input-select peer w-24"
                                    wire:model="form.quantityCode"
                                >
                                    <option value="PIECE">{{ __('care-plan.units') }}</option>
                                    <option value="MINUTE">{{ __('care-plan.minutes') }}</option>
                                </select>
                            </div>
                            <x-input-error for="form.quantity" />
                            <x-input-error for="form.quantityCode" />
                        </div>
                        @include('livewire.care-plan.activity.parts.draft-period', ['prefix' => 'care-plan-service-activity'])
                    </div>
                </fieldset>

                @include('livewire.care-plan.activity.parts.draft-reasons', ['prefix' => 'care-plan-service-activity'])
                @include('livewire.care-plan.activity.parts.draft-additional', ['prefix' => 'care-plan-service-activity'])
                @include('livewire.care-plan.activity.parts.draft-actions')
            </form>
        @endif
    </x-dialog-drawer>

    <x-dialog-drawer
        id="care-plan-service-catalog-drawer"
        x-model="$wire.showCatalog"
        :stopClickPropagation="true"
        maxWidth="4/5"
        zIndex="44"
        onCloseClick="$wire.showCatalog = false"
    >
        <x-slot name="title">{{ __('care-plan.search_service') }}</x-slot>

        @if ($showCatalog)
            <livewire:dictionary.service-catalog
                :legal-entity="legalEntity()"
                :selection-mode="true"
                :allow-group-selection="true"
                :request-allowed-only="true"
                selection-event="care-plan-service-selected"
                :key="'care-plan-service-catalog-' . $carePlanId"
            />
        @endif

        <div class="mt-8">
            <button type="button" @click="$wire.showCatalog = false" class="button-minor">{{ __('forms.cancel') }}</button>
        </div>
    </x-dialog-drawer>
</div>

<div
    x-data="{
        isOpen: false,

        normalize(value) {
            return (value || '').replace(/[^A-Z0-9]/gi, '').toUpperCase();
        },

        get filteredOptions() {
            const value = this.normalize($wire.number);

            return $wire.options.filter((option) => ! value || this.normalize(option.requisition).includes(value));
        },

        get isSelected() {
            const option = $wire.options.find((option) => option.id === $wire.selectedId);

            return option !== undefined && this.normalize(option.requisition) === this.normalize($wire.number);
        },

        updateNumber(value, isPasted = false) {
            const number = this.normalize(value);

            $wire.number = number.match(/.{1,4}/g)?.join('-') || '';
            this.isOpen = true;

            if (number !== '' && (isPasted || number.length === 16)) {
                return this.search();
            }
        },

        async search() {
            if (! $wire.number || this.isSelected) {
                return;
            }

            this.isOpen = false;
            await $wire.search();
            this.isOpen = $wire.selectedId === null && $wire.pendingId === null;
        },

        select(option) {
            this.isOpen = false;

            return $wire.select(option.id);
        },
    }"
    x-intersect.once="$wire.loadOptions()"
    @click.outside="isOpen = false"
    @if ($pendingId !== null) wire:poll.5s="checkPendingUse" @endif
>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    <div class="form-row-2">
        <div class="form-group group">
            <div class="relative">
                <input
                    type="text"
                    id="requisitionNumber"
                    class="input pr-7! peer @error('number') input-error @enderror uppercase"
                    placeholder=" "
                    autocomplete="off"
                    :value="$wire.number"
                    @focus="isOpen = true"
                    @input="
                        updateNumber($el.value);
                        $el.value = $wire.number;
                    "
                    @paste.prevent="updateNumber($event.clipboardData.getData('text'), true)"
                    @keydown.enter.prevent="search()"
                    @keydown.escape="isOpen = false"
                    wire:loading.attr="disabled"
                    wire:target="search,select"
                />

                <label for="requisitionNumber" class="label" title="{{ __('ehealth-marking.label') }}">
                    {{ __('encounters.referral_number') }}
                </label>

                <div class="absolute inset-y-0 end-0 flex items-center">
                    <button
                        type="button"
                        @click="updateNumber('')"
                        wire:loading.attr="disabled"
                        wire:target="search,select"
                        class="text-gray-400 hover:text-gray-600"
                    >
                        @icon('close', 'w-4 h-4')
                    </button>
                </div>

                <div
                    x-show="isOpen"
                    x-cloak
                    class="absolute top-full left-0 z-20 mt-1 max-h-64 w-full overflow-auto rounded-lg border border-gray-200 bg-white p-1 shadow-lg dark:border-gray-700 dark:bg-gray-800"
                >
                    <template x-for="option in filteredOptions" :key="option.id">
                        <button
                            type="button"
                            @click="select(option)"
                            class="w-full rounded-md px-3 py-2 text-left hover:bg-gray-100 dark:hover:bg-gray-700"
                        >
                            <div class="font-medium text-gray-900 dark:text-white" x-text="option.requisition"></div>
                            <div
                                class="text-sm text-gray-500 dark:text-gray-400"
                                x-text="[option.serviceName, option.description].join(' · ')"
                            ></div>
                            <div class="text-sm text-gray-500 dark:text-gray-400" x-text="option.programName"></div>
                            <div class="text-sm text-gray-500 dark:text-gray-400" x-text="option.identity"></div>
                            <div class="text-xs text-gray-500 dark:text-gray-400" x-text="'UUID: ' + option.id"></div>
                        </button>
                    </template>

                    <div
                        x-show="filteredOptions.length === 0"
                        class="px-3 py-2 text-sm text-gray-500 dark:text-gray-400"
                    >
                        {{ __('encounters.messages.referral_not_found') }}
                    </div>
                </div>
            </div>

            <button
                type="button"
                class="button-primary mt-2"
                @click="search()"
                wire:loading.attr="disabled"
                wire:target="search,select"
                x-show="! isSelected"
                x-cloak
            >
                {{ __('forms.search') }}
            </button>

            <p class="text-sm text-gray-500 dark:text-gray-400" wire:loading wire:target="search,select">
                {{ __('encounters.referral_loading') }}
            </p>

            @if ($pendingId !== null)
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('encounters.messages.referral_use_pending') }}</p>
                <button
                    type="button"
                    wire:click="checkUse"
                    wire:loading.attr="disabled"
                    wire:target="checkUse"
                    class="text-link mt-2 text-xs"
                >
                    {{ __('care-plan.submission_check') }}
                </button>
            @else
                <p class="text-sm text-gray-500 dark:text-gray-400" x-show="isSelected" x-cloak>
                    {{ __('encounters.referral_selected') }}
                </p>
                <p class="text-sm text-gray-500 dark:text-gray-400" x-show="! isSelected" x-cloak>
                    {{ __('encounters.referral_number_hint') }}
                </p>
            @endif

            @error('number')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>
    </div>
</div>

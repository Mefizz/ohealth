@use(App\Models\MedicalEvents\Sql\ServiceRequestRequest)

@can('complete', ServiceRequestRequest::class)
    @if ($showCompleteModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/50" aria-modal="true" role="dialog">
            <div class="relative w-full max-w-lg rounded-lg bg-white p-6 shadow dark:bg-gray-800">
                <button
                    type="button"
                    wire:click="$set('showCompleteModal', false)"
                    class="absolute top-3 right-2.5 ml-auto inline-flex h-8 w-8 items-center justify-center rounded-lg bg-transparent text-sm text-gray-400 hover:bg-gray-200 hover:text-gray-900 dark:hover:bg-gray-600 dark:hover:text-white"
                >
                    <svg class="h-3 w-3" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 14 14">
                        <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m1 1 6 6m0 0 6 6M7 7l6-6M7 7l-6 6" />
                    </svg>
                    <span class="sr-only">Закрити</span>
                </button>
                <div class="mt-2 text-center">
                    <h3 class="mb-5 text-lg font-bold text-gray-900 dark:text-white">
                        {{ __('care-plan.referral_complete_title') }}
                    </h3>
                    <div class="mb-4 text-left">
                        <label for="emzType" class="mb-2 block text-sm font-medium text-gray-900 dark:text-white">
                            {{ __('care-plan.referral_complete_emz_type') }} *
                        </label>
                        <select
                            id="emzType"
                            wire:model.live="completionForm.resourceType"
                            class="block w-full rounded-lg border border-gray-300 bg-gray-50 p-2.5 text-sm text-gray-900 focus:border-blue-500 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                        >
                            @foreach ($this->completionTypes as $type)
                                <option value="{{ $type }}">{{ __('care-plan.emz_type.' . $type) }}</option>
                            @endforeach
                        </select>
                        @error('completionForm.resourceType')
                            <p class="text-error">{{ $message }}</p>
                        @enderror
                    </div>
                    <div class="mb-5 text-left">
                        <label for="emzUuid" class="mb-2 block text-sm font-medium text-gray-900 dark:text-white">
                            {{ __('care-plan.referral_complete_emz_select') }} *
                        </label>
                        @if ($this->completionResources === [])
                            <p class="text-sm text-amber-700 dark:text-amber-300">
                                {{ __('care-plan.referral_complete_emz_empty') }}
                            </p>
                        @else
                            <select
                                id="emzUuid"
                                wire:model.live.change="completionForm.resourceUuid"
                                class="block w-full rounded-lg border border-gray-300 bg-gray-50 p-2.5 text-sm text-gray-900 focus:border-blue-500 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                            >
                                <option value="">Оберіть запис…</option>
                                @foreach ($this->completionResources as $resource)
                                    <option value="{{ $resource['uuid'] }}">{{ $resource['label'] }}</option>
                                @endforeach
                            </select>
                        @endif
                        @error('completionForm.resourceUuid')
                            <p class="text-error">{{ $message }}</p>
                        @enderror
                    </div>
                    <div class="flex justify-center gap-3">
                        <button
                            wire:click="confirmComplete"
                            type="button"
                            class="inline-flex items-center rounded-lg bg-blue-600 px-5 py-2.5 text-center text-sm font-medium text-white hover:bg-blue-800 focus:ring-4 focus:ring-blue-300 focus:outline-none disabled:opacity-50 dark:focus:ring-blue-800"
                            @disabled($completionForm->resourceUuid === '')
                        >
                            Підтвердити погашення
                        </button>
                        <button
                            wire:click="$set('showCompleteModal', false)"
                            type="button"
                            class="rounded-lg border border-gray-200 bg-white px-5 py-2.5 text-sm font-medium text-gray-500 hover:bg-gray-100 hover:text-gray-900 focus:z-10 focus:ring-4 focus:ring-gray-200 focus:outline-none dark:border-gray-500 dark:bg-gray-700 dark:text-gray-300 dark:hover:bg-gray-600 dark:hover:text-white dark:focus:ring-gray-600"
                        >
                            Скасувати
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif
@endcan

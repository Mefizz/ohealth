@use('App\Enums\Person\AuthenticationMethod')
@use('App\Enums\Person\ApprovalStatus')
@use('App\Enums\JobStatus')
@use('App\Enums\CarePlanStatus')
@use('App\Models\Person\Person')

<div
    @if (!$this->isInpatient) wire:init="loadAuthMethods" @endif
    data-livewire-background-actions="checkApprovalJobStatus checkSmsResendStatus event:refreshApprovals"
>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    @if ($requestLinkId !== null)
        <div wire:poll.2s="checkApprovalJobStatus" class="hidden"></div>
    @endif

    {{-- Fieldset 1: List of Approvals --}}
    <fieldset class="fieldset !mb-6 !max-w-full !rounded-xl !border-gray-100 bg-white !p-6 !shadow-none dark:!border-gray-700 dark:bg-gray-800">
        <legend class="legend flex items-center justify-between">
            <span>{{ __('care-plan.access_management') }}</span>
            @if ($requestLinkId !== null)
                <span class="flex items-center gap-2 text-xs font-normal text-blue-600 dark:text-blue-400">
                    <svg class="h-3.5 w-3.5 animate-spin" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8z"></path>
                    </svg>
                    {{ __('care-plan.approval_processing') }}
                </span>
            @endif
        </legend>

        <x-tables.index
            :columns="[
                ['label' => __('care-plan.granted_to')],
                ['label' => __('forms.status.label')],
                ['label' => __('forms.date')],
                ['label' => __('forms.actions'), 'class' => 'text-right'],
            ]"
            class="mt-4"
        >
            @forelse ($this->approvals as $approval)
                @php
                    $isShared = $approval->approvableType === Person::class;
                    $approvalStatus = $approval->grantsAccess() ? ApprovalStatus::ACTIVE : ApprovalStatus::PENDING;
                @endphp
                <tr wire:key="care-plan-approval-{{ $approval->id }}">
                    <td>
                        <div class="flex flex-col">
                            <span class="font-medium text-gray-900 dark:text-white">
                                {{ $approval->grantedToDetails['name'] }}
                            </span>
                            <span class="text-xs text-gray-500 dark:text-gray-400">
                                {{ $approval->grantedToDetails['description'] }}
                                @if ($isShared)
                                    {{ __('care-plan.shared_approval') }}
                                @endif
                            </span>
                        </div>
                    </td>
                    <td>
                        <span class="badge {{ $approvalStatus->color() }}">
                            {{ $approvalStatus->label() }}
                        </span>
                    </td>
                    <td>
                        {{ $approval->createdAt?->format('d.m.Y H:i') ?? '-' }}
                    </td>
                    <td class="index-table-td-actions text-right">
                        @if (!$isShared && $approval->isRequestPending())
                            <button
                                type="button"
                                wire:click="resumeApproval('{{ $approval->uuid }}')"
                                wire:loading.attr="disabled"
                                wire:target="resumeApproval"
                                class="button-minor"
                            >
                                {{ __('care-plan.submission_check') }}
                            </button>
                        @elseif ($approval->grantsAccess())
                            <button
                                type="button"
                                wire:click="cancelApproval('{{ $approval->uuid }}')"
                                wire:confirm="{{ __($isShared ? 'care-plan.confirm_cancel_shared_approval' : 'care-plan.confirm_cancel_approval') }}"
                                wire:loading.attr="disabled"
                                wire:target="cancelApproval"
                                class="button-secondary px-3 py-1 text-xs text-red-600 hover:text-red-800 dark:text-red-400 dark:hover:text-red-200"
                            >
                                {{ __('care-plan.revoke_approval') }}
                            </button>
                        @else
                            <div class="flex items-center justify-end gap-2">
                                <button
                                    type="button"
                                    wire:click="cancelApproval('{{ $approval->uuid }}')"
                                    wire:confirm="{{ __($isShared ? 'care-plan.confirm_cancel_shared_approval' : 'care-plan.confirm_cancel_approval') }}"
                                    wire:loading.attr="disabled"
                                    wire:target="cancelApproval"
                                    class="button-secondary px-3 py-1 text-xs text-red-600 hover:text-red-800 dark:text-red-400 dark:hover:text-red-200"
                                >
                                    {{ __('care-plan.revoke_approval') }}
                                </button>
                                @if (!$this->isReadOnly)
                                    <button
                                        type="button"
                                        wire:click="recreateApproval('{{ $approval->uuid }}')"
                                        class="button-secondary px-3 py-1 text-xs text-gray-600 hover:text-gray-900 dark:text-gray-300 dark:hover:text-white"
                                        title="Перестворити запит, якщо старий завис або СМС не приходить"
                                    >
                                        {{ __('care-plan.recreate_approval') ?? 'Запросити новий' }}
                                    </button>
                                    <button
                                        type="button"
                                        wire:click="resumeApproval('{{ $approval->uuid }}')"
                                        class="button-primary px-3 py-1 text-xs"
                                    >
                                        {{ __('forms.confirm') }}
                                    </button>
                                @endif
                            </div>
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="4" class="!py-6 text-center text-gray-400">
                        {{ __('care-plan.no_approvals_found') }}
                    </td>
                </tr>
            @endforelse
        </x-tables.index>
    </fieldset>

    {{-- Fieldset 2: Create New Approval Form --}}
    <fieldset class="fieldset !mb-6 !max-w-full !rounded-xl !border-gray-100 bg-white !p-6 !shadow-none dark:!border-gray-700 dark:bg-gray-800">
        <legend class="legend">{{ __('care-plan.grant_access') }}</legend>

        <div class="mt-4">
            @if (empty($this->carePlan->uuid))
                <div
                    class="rounded-lg border border-yellow-200 bg-yellow-50 p-4 text-sm text-yellow-800 dark:border-yellow-900/30 dark:bg-gray-700/50 dark:text-yellow-300"
                    role="alert"
                >
                    {{ __('care-plan.cannot_grant_unregistered') }}
                </div>
            @elseif ($this->isReadOnly)
                <div
                    class="rounded-lg border border-gray-200 bg-gray-50 p-4 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-700/50 dark:text-gray-300"
                    role="alert"
                >
                    {{ __('care-plan.cannot_grant_terminal', ['status' => CarePlanStatus::labelFor($this->carePlan->status)]) }}
                </div>
            @elseif ($requestLinkId !== null)
                <div
                    class="rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm text-blue-800 dark:border-blue-900/30 dark:bg-gray-700/50 dark:text-blue-300"
                    role="alert"
                >
                    <div class="flex items-center gap-2">
                        <svg class="h-4 w-4 flex-shrink-0 animate-spin" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8z"></path>
                        </svg>
                        {{ __($this->isInpatient ? 'care-plan.inpatient_access_processing' : 'care-plan.approval_processing') }}
                    </div>
                </div>
            @else
                @if ($this->approvals->first()?->inpatientAccessStatus() === JobStatus::FAILED)
                    <p class="mb-4 text-sm text-red-600 dark:text-red-400" role="alert">
                        {{ __('care-plan.inpatient_access_failed') }}
                    </p>
                @endif
                <form wire:submit.prevent="createApproval" class="form">
                    <div class="form-row-2">
                        <div class="form-group group">
                            @if (empty($this->employees))
                                <p class="text-sm text-gray-500 dark:text-gray-400">
                                    {{ __('care-plan.no_employees_found') }}
                                </p>
                            @else
                                <select
                                    class="input-select peer"
                                    id="employee_uuid"
                                    wire:model.live="form.employeeUuid"
                                >
                                    <option value="">{{ __('care-plan.select_employee') }}</option>
                                    @foreach ($this->employees as $employeeUuid => $employeeName)
                                        <option value="{{ $employeeUuid }}">{{ $employeeName }}</option>
                                    @endforeach
                                </select>
                                <label for="employee_uuid" class="label"> {{ __('care-plan.employee') }} * </label>
                                @error('form.employeeUuid')
                                    <p class="text-error mt-1 text-xs">{{ $message }}</p>
                                @enderror
                            @endif
                        </div>

                        @if ($this->isInpatient)
                            <div
                                class="rounded-lg border border-blue-200 bg-blue-50 p-3 text-sm text-blue-800 dark:border-blue-900/30 dark:bg-gray-700/50 dark:text-blue-300"
                                role="status"
                            >
                                {{ __('care-plan.approval_inpatient_no_sms') }}
                            </div>
                        @elseif (!empty($authMethods))
                            <div class="form-group group">
                                <select
                                    class="input-select peer"
                                    wire:model.live="form.authMethodUuid"
                                    id="selectedAuthMethodUuid"
                                    x-effect="if ($wire.form.authMethodUuid && $el.value !== $wire.form.authMethodUuid) $nextTick(() => $el.value = $wire.form.authMethodUuid)"
                                >
                                    <option value="">{{ __('care-plan.choose_auth_method') }}</option>
                                    @foreach ($authMethods as $method)
                                        @php
                                            $methodDetails = array_filter([
                                                $method['alias'] ?? null,
                                                $method['confidant_person']['name'] ?? null,
                                                AuthenticationMethod::confirmationPhone($method),
                                            ]);
                                        @endphp
                                        <option
                                            value="{{ $method['uuid'] }}"
                                            wire:key="care-plan-auth-method-{{ $method['uuid'] }}"
                                            @selected($method['uuid'] === $form->authMethodUuid)
                                        >
                                            {{ __('care-plan.approval_method_' . strtolower($method['type'])) }}{{ $methodDetails !== [] ? ' — ' . implode(' · ', $methodDetails) : '' }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('form.authMethodUuid')
                                    <p class="text-error">{{ $message }}</p>
                                @enderror
                                <label for="selectedAuthMethodUuid" class="label">
                                    {{ __('care-plan.auth_method') }} *
                                </label>
                            </div>
                        @endif
                    </div>

                    @unless ($this->isInpatient)
                        <p class="text-sm text-gray-600 dark:text-gray-300">
                            {{ __('care-plan.approval_method_selection_help') }}
                        </p>
                    @endunless
                    <div class="mt-4 flex justify-end">
                        <button
                            type="submit"
                            class="button-primary"
                            wire:loading.attr="disabled"
                            wire:target="createApproval"
                            @disabled($this->hasSelectedEmployeeAccess)
                        >
                            <span
                                wire:loading.remove
                                wire:target="createApproval"
                            >{{ __($this->hasSelectedEmployeeAccess ? 'care-plan.access_already_granted' : 'care-plan.grant_access_btn') }}</span>
                            <span wire:loading wire:target="createApproval">{{ __('forms.loading') }}</span>
                        </button>
                    </div>
                </form>
            @endif
        </div>
    </fieldset>

    @include('livewire.care-plan.modals.authentication')
    @include('livewire.care-plan.modals.method-selection')
</div>

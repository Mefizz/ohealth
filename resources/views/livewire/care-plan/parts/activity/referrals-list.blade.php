@use('App\Enums\CarePlanActivityKind')
@use('App\Enums\JobStatus')
@use('App\Enums\Person\ServiceRequestStatus')
@use('App\Models\MedicalEvents\Sql\ServiceRequestRequest')

<div class="rounded-xl border border-gray-100 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
    <div class="mb-4 flex items-center justify-between">
        <h3 class="text-sm font-bold tracking-wider text-gray-500 uppercase dark:text-gray-400">
            {{
                $card->kind === CarePlanActivityKind::DEVICE_REQUEST->value
                ? 'Виписані електронні рецепти на МВ'
                : 'Виписані направлення'
            }}
        </h3>
        @if ($this->referrals !== [])
            <span class="text-xs text-gray-400 dark:text-gray-500">{{ count($this->referrals) }} шт.</span>
        @endif
    </div>

    @if ($this->referrals === [])
        <p class="text-sm text-gray-500 dark:text-gray-400">
            {{
                $card->kind === CarePlanActivityKind::DEVICE_REQUEST->value
                ? 'Ще немає виписаних електронних рецептів на медичні вироби для цього призначення. Після успішного створення в ЕСОЗ тут з’явиться номер, статус і доступні дії.'
                : 'Ще немає виписаних направлень для цього призначення. Після успішного створення в ЕСОЗ тут з’явиться номер, статус і доступні дії.'
            }}
        </p>
    @else
        <div class="space-y-3">
            @foreach ($this->referrals as $referral)
                <div
                    class="rounded-lg border border-gray-100 bg-gray-50 p-4 text-sm dark:border-gray-600 dark:bg-gray-900/60"
                    wire:key="referral-{{ $referral->uuid }}"
                >
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="min-w-0 space-y-2">
                            <div class="flex flex-wrap items-center gap-3">
                                <span class="font-bold text-gray-900 dark:text-gray-100">
                                    № {{ $referral->requestNumber ?? '—' }}
                                </span>
                                <span class="badge {{ $referral->statusBadge }}"> {{ $referral->statusLabel }} </span>
                            </div>
                            <div class="font-mono text-xs break-all text-gray-400">UUID: {{ $referral->uuid }}</div>
                            <div class="flex flex-wrap gap-x-4 gap-y-1 text-gray-600 dark:text-gray-300">
                                <span>Код: {{ $referral->productCode ?? '—' }}</span>
                                <span>Кількість: {{ $referral->quantity ?? '—' }}</span>
                                @if ($referral->categoryLabel !== '—')
                                    <span>Категорія: {{ $referral->categoryLabel }}</span>
                                @endif
                                @if ($referral->priorityLabel !== '—')
                                    <span>Пріоритет: {{ $referral->priorityLabel }}</span>
                                @endif
                            </div>
                            @if ($referral->period !== null)
                                <div class="text-xs text-gray-400 dark:text-gray-500">{{ $referral->period }}</div>
                            @endif
                            @if ($referral->employeeName)
                                <div class="text-xs text-gray-400 dark:text-gray-500">
                                    Виписав: {{ $referral->employeeName }}
                                </div>
                            @endif
                            @if ($referral->note)
                                <div class="text-xs text-gray-500 italic dark:text-gray-400">
                                    {{ $referral->note }}
                                </div>
                            @endif
                        </div>

                        <div class="flex shrink-0 flex-wrap items-center gap-3">
                            <button
                                type="button"
                                class="flex items-center gap-1 text-gray-500 transition-colors hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200"
                                title="{{ __('care-plan.referral_sync_from_ehealth') }}"
                                @if ($referral->kind === CarePlanActivityKind::SERVICE_REQUEST->value)
                                    wire:click="$dispatch('sync-service-request-request', { uuid: '{{ $referral->uuid }}' })"
                                @else
                                    wire:click="$dispatch('sync-device-request-request', { uuid: '{{ $referral->uuid }}' })"
                                @endif
                            >
                                @icon('refresh', 'w-4 h-4')
                                <span class="text-xs">{{ __('care-plan.referral_sync_from_ehealth') }}</span>
                            </button>

                            @if (($submissionStates[$referral->uuid]['status'] ?? null) !== JobStatus::PENDING->value && in_array($referral->status, [ServiceRequestStatus::DRAFT, ServiceRequestStatus::NEW], true) && ($referral->kind === CarePlanActivityKind::DEVICE_REQUEST->value || $referral->status === ServiceRequestStatus::DRAFT))
                                @if ($referral->kind === CarePlanActivityKind::SERVICE_REQUEST->value)
                                    <button
                                        type="button"
                                        class="flex items-center gap-1 text-green-500 transition-colors hover:text-green-600 dark:text-green-400 dark:hover:text-green-300"
                                        title="Підписати КЕП"
                                        wire:click="$dispatch('issue-care-plan-service-request', { activityId: {{ $card->id }} })"
                                    >
                                        @icon('key', 'w-4 h-4')
                                        <span class="text-xs">Підписати</span>
                                    </button>
                                @else
                                    <a
                                        href="{{ route('persons.device-requests.edit', ['legalEntity' => legalEntity(), 'person' => $carePlan->personId, 'deviceRequest' => $referral->uuid]) }}"
                                        class="flex items-center gap-1 text-green-500 transition-colors hover:text-green-600 dark:text-green-400 dark:hover:text-green-300"
                                    >
                                        @icon('key', 'w-4 h-4')
                                        <span class="text-xs">{{ __('device-requests.labels.open_draft') }}</span>
                                    </a>
                                @endif
                            @endif

                            @if ($referral->status === ServiceRequestStatus::ACTIVE)
                                <button
                                    type="button"
                                    class="flex items-center gap-1 text-blue-500 transition-colors hover:text-blue-600 dark:text-blue-400 dark:hover:text-blue-300"
                                    title="Друк пам'ятки"
                                    @if ($referral->kind === CarePlanActivityKind::SERVICE_REQUEST->value)
                                        wire:click="$dispatch('print-service-request', { uuid: '{{ $referral->uuid }}' })"
                                    @else
                                        wire:click="$dispatch('print-device-request', { uuid: '{{ $referral->uuid }}' })"
                                    @endif
                                >
                                    @icon('printer', 'w-4 h-4')
                                    <span class="text-xs">Пам'ятка</span>
                                </button>
                                @if ($referral->kind === CarePlanActivityKind::DEVICE_REQUEST->value)
                                    <a
                                        href="{{ route('persons.device-requests', ['legalEntity' => legalEntity(), 'person' => $carePlan->personId]) }}"
                                        class="text-link text-xs"
                                    >
                                        {{ __('device-requests.labels.registry') }}
                                    </a>
                                @else
                                    @if ($this->canManageActivities)
                                        <button
                                            type="button"
                                            class="flex items-center gap-1 text-yellow-600 transition-colors hover:text-yellow-500 dark:text-yellow-400 dark:hover:text-yellow-300"
                                            title="Повторно надіслати SMS"
                                            wire:click="$dispatch('resend-service-request-sms', { uuid: '{{ $referral->uuid }}' })"
                                        >
                                            @icon('mail', 'w-4 h-4')
                                            <span class="text-xs">SMS</span>
                                        </button>
                                    @endif
                                    @if (!$this->isTerminalCarePlan)
                                        @can('manage', $carePlan)
                                            @can('recall', ServiceRequestRequest::class)
                                                <button
                                                    type="button"
                                                    class="flex items-center gap-1 text-amber-600 transition-colors hover:text-amber-500 dark:text-amber-400 dark:hover:text-amber-300"
                                                    title="Відкликати (за непотрібністю)"
                                                    wire:click="$dispatch('recall-service-request', { uuid: '{{ $referral->uuid }}' })"
                                                >
                                                    @icon('trash', 'w-4 h-4')
                                                    <span class="text-xs">Відкликати</span>
                                                </button>
                                            @endcan
                                            @can('cancel', ServiceRequestRequest::class)
                                                <button
                                                    type="button"
                                                    class="flex items-center gap-1 text-red-500 transition-colors hover:text-red-400 dark:text-red-400 dark:hover:text-red-300"
                                                    title="Позначити внесеним помилково"
                                                    wire:click="$dispatch('cancel-service-request', { uuid: '{{ $referral->uuid }}' })"
                                                >
                                                    @icon('trash', 'w-4 h-4')
                                                    <span class="text-xs">Внесено помилково</span>
                                                </button>
                                            @endcan
                                        @endcan
                                    @endif
                                @endif
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>

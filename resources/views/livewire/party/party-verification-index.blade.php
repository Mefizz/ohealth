@use(App\Enums\Party\VerificationDirection)
@use(App\Enums\Party\VerificationStatus)
@use(App\Models\Relations\Party)

<div>
    <x-header-navigation class="items-start">
        <x-slot name="title">{{ __('party_verification.verification_list') }}</x-slot>

        <div class="mt-3 ml-0 flex flex-col gap-1 self-start">
            @can('syncVerification', Party::class)
                <button
                    type="button"
                    wire:click="{{ !$isSyncing ? 'sync' : '' }}"
                    @disabled($isSyncing)
                    class="{{ $isSyncing ? 'button-sync-disabled' : 'button-sync' }} flex items-center gap-2 whitespace-nowrap"
                >
                    @icon('refresh', 'w-4 h-4')
                    {{ __('forms.synchronise_with_eHealth') }}
                </button>
                @if ($canDetailsSync && ! $canBulkSync)
                    <p class="max-w-md text-sm text-gray-500">{{ __('party_verification.messages.sync_details_hint') }}</p>
                @endif
            @endcan
        </div>

        <x-slot name="navigation">
            <div class="-my-4 flex flex-col">
                <div class="form-row-4">
                    <div class="form-group group">
                        <select
                            wire:model.live="dracsDeathStatus"
                            id="dracsDeathStatus"
                            class="input-select peer"
                        >
                            <option value="">{{ __('forms.all') }}</option>
                            @foreach (VerificationStatus::DRACS_DEATH_FILTER_OPTIONS as $filterStatus)
                                <option value="{{ $filterStatus->value }}">
                                    {{ $dictionaries[VerificationStatus::DICTIONARY][$filterStatus->value] ?? $filterStatus->label() }}
                                </option>
                            @endforeach
                        </select>
                        <label
                            for="dracsDeathStatus"
                            class="label"
                        >{{ __('forms.dracs_status') }}</label>
                    </div>
                </div>
            </div>
        </x-slot>
    </x-header-navigation>

    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    <div class="shift-content mt-8 flow-root pl-3.5">
        <div class="max-w-screen-xl">
            @if ($verifications->isNotEmpty())
                <x-tables.index
                    :paginator="$verifications"
                    :columns="[
                        ['label' => __('forms.employee'), 'class' => 'w-[19%] px-4!'],
                        ['label' => __('party_verification.status'), 'class' => 'w-[12%] px-3!'],
                        ...array_map(
                            fn (VerificationDirection $direction) => ['label' => $direction->label(), 'class' => 'w-[12%] px-3!'],
                            VerificationDirection::cases()
                        ),
                        ['label' => __('forms.action'), 'class' => 'w-[9%] px-3!'],
                    ]"
                >
                    @foreach ($verifications as $item)
                        <tr wire:key="verif-{{ $item['party_id'] }}">
                            <td class="index-table-td-primary px-4!">
                                <span title="{{ $item['party_id'] }}">{{ $item['party_name'] }}</span>
                            </td>

                            <td class="px-3! *:inline-block *:whitespace-normal">
                                <x-verification-status-badge
                                    :status="$item['verification_status']"
                                    :label="$dictionaries[VerificationStatus::DICTIONARY][$item['verification_status']] ?? null"
                                />
                            </td>

                            @foreach (VerificationDirection::cases() as $direction)
                                @php
                                    $directionStatus = $item['details'][$direction->value]['verification_status'] ?? '-';
                                @endphp
                                <td class="px-3! *:inline-block *:whitespace-normal">
                                    <x-verification-status-badge
                                        :status="$directionStatus"
                                        :label="$dictionaries[VerificationStatus::DICTIONARY][$directionStatus] ?? null"
                                    />
                                </td>
                            @endforeach

                            <td class="index-table-td-actions px-3!">
                                @if ($item['local_id'])
                                    <x-patient.record-actions
                                        :href="route('party.verification.show', ['legalEntity' => $legalEntity->id, 'party' => $item['local_id']])"
                                    />
                                @else
                                    <span title="{{ __('forms.party_not_found_locally') }}">—</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-tables.index>
            @else
                <x-nothing-found />
            @endif
        </div>
    </div>
</div>

@use('App\Enums\Person\ServiceRequestStatus')

<style>
    .memo {
        max-width: 600px;
        margin: 0 auto;
        padding: 40px;
        border: 1px solid #ccc;
        border-radius: 8px;
        font-family: sans-serif;
        font-size: 14px;
    }
    .memo h2 {
        color: #1e3a8a;
    }
    .memo h2,
    .memo-number,
    .memo-barcode,
    .memo-advice {
        text-align: center;
    }
    .memo-barcode img {
        max-width: 100%;
        height: auto;
    }
    .memo-barcode div {
        margin-top: 4px;
        font-family: monospace;
        font-size: 12px;
    }
    .memo table {
        width: 100%;
        margin-top: 20px;
        border-top: 1px solid #eee;
        border-collapse: collapse;
    }
    .memo th,
    .memo td {
        padding: 8px 0;
        text-align: left;
    }
    .memo-advice {
        margin-top: 40px;
        color: #888;
        font-size: 12px;
    }
</style>

<div class="memo">
    <h2>{{ __('referrals.memo.title') }}</h2>
    <p class="memo-number">{{ __('referrals.memo.number', ['number' => $requisition]) }}</p>
    <div class="memo-barcode">
        <img alt="CODE128 {{ $requisition }}" src="data:image/png;base64,{{ $barcode }}" />
        <div>{{ $requisition }}</div>
    </div>
    <table>
        <tr>
            <th>{{ __('referrals.memo.type') }}</th>
            <td>{{ __('care-plan.referral_printout_type_service') }}</td>
        </tr>
        <tr>
            <th>{{ __('referrals.memo.status') }}</th>
            <td>{{ ServiceRequestStatus::labelFor($serviceRequest->status) }}</td>
        </tr>
        <tr>
            <th>{{ __('referrals.memo.patient') }}</th>
            <td>{{ $serviceRequest->person->fullName }}</td>
        </tr>
        <tr>
            <th>{{ __('referrals.memo.service') }}</th>
            <td>{{ $serviceRequest->serviceId }}</td>
        </tr>
        <tr>
            <th>{{ __('referrals.memo.quantity') }}</th>
            <td>{{ __('referrals.memo.quantity_value', ['quantity' => (float) $serviceRequest->quantity]) }}</td>
        </tr>
        <tr>
            <th>{{ __('referrals.memo.period') }}</th>
            <td>
                {{ $serviceRequest->startedAt?->format('d.m.Y') ?? '—' }} — {{ $serviceRequest->endedAt?->format('d.m.Y') ?? '—' }}
            </td>
        </tr>
        <tr>
            <th>{{ __('referrals.memo.doctor') }}</th>
            <td>{{ $doctorName }}</td>
        </tr>
        <tr>
            <th>{{ __('referrals.memo.note') }}</th>
            <td>{{ $serviceRequest->note }}</td>
        </tr>
    </table>
    <p class="memo-advice">{{ __('referrals.memo.advice') }}</p>
</div>

<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequest;

use App\Classes\eHealth\EHealth;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository;
use App\Traits\LogsExceptions;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Picqer\Barcode\BarcodeGeneratorPNG;
use Throwable;

/**
 * Ways to give the patient the number of an issued service request: the SMS sent by eHealth and the printed memo.
 * The page with the list calls it by an event.
 */
class ServiceRequestMemo extends Component
{
    use LogsExceptions;

    /**
     * Width of the narrowest bar of the barcode in pixels.
     */
    protected const int BARCODE_BAR_WIDTH = 2;

    /**
     * Height of the barcode in pixels.
     */
    protected const int BARCODE_HEIGHT = 60;

    #[Locked]
    public int $personId;

    /**
     * Events of the page with the list of service requests.
     *
     * @var array<string, string>
     */
    protected $listeners = [
        'resend-service-request-sms' => 'resendSms',
        'print-service-request' => 'printMemo',
    ];

    /**
     * Set the patient whose service requests are shown on the page.
     *
     * @param  int  $personId
     * @return void
     */
    public function mount(int $personId): void
    {
        $this->personId = $personId;
    }

    /**
     * Send the patient the SMS about the service request again.
     *
     * @param  string  $uuid
     * @return void
     */
    public function resendSms(string $uuid): void
    {
        $record = $this->findRecord($uuid);

        if ($record === null) {
            Session::flash('error', __('referrals.messages.not_found'));

            return;
        }

        try {
            EHealth::serviceRequest()->resendSms($record->person->uuid, $record->uuid)->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle(
                'Error while resending the SMS about a service request',
                $exception->getCode() === Response::HTTP_FORBIDDEN ? __('care-plan.referral_sms_forbidden') : null,
            );

            return;
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());

            return;
        }

        Session::flash('success', __('care-plan.referral_sms_resent'));
    }

    /**
     * Pass the memo about the service request to the browser for printing.
     *
     * @param  string  $uuid
     * @return void
     */
    public function printMemo(string $uuid): void
    {
        $record = $this->findRecord($uuid);

        if ($record === null) {
            Session::flash('error', __('referrals.messages.not_found'));

            return;
        }

        $requisition = $record->requestNumber ?: $record->uuid;

        try {
            $memo = view('livewire.service-request.parts.memo', [
                'serviceRequest' => $record,
                'requisition' => $requisition,
                'barcode' => $this->barcode($requisition),
                'doctorName' => Repository::serviceRequest()->requesterName($record),
            ])->render();
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Error while preparing the memo about a service request',
                __('referrals.messages.memo_failed'),
            );

            return;
        }

        $this->dispatch('service-request-memo-prepared', html: $memo);
    }

    /**
     * Render the messages and the listener that prints the memo.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.service-request.service-request-memo');
    }

    /**
     * Find the service request of the patient the user may read.
     *
     * @param  string  $uuid
     * @return ServiceRequestRequest|null
     */
    protected function findRecord(string $uuid): ?ServiceRequestRequest
    {
        return ServiceRequestRequest::readableFor(Person::findOrFail($this->personId), Auth::user(), legalEntity())
            ->whereUuid($uuid)
            ->with(['person', 'employee.party'])
            ->first();
    }

    /**
     * CODE128 barcode of the service request number as a base64 PNG image.
     *
     * @param  string  $requisition
     * @return string
     */
    protected function barcode(string $requisition): string
    {
        $generator = new BarcodeGeneratorPNG();

        return base64_encode($generator->getBarcode(
            $requisition,
            $generator::TYPE_CODE_128,
            self::BARCODE_BAR_WIDTH,
            self::BARCODE_HEIGHT,
        ));
    }
}

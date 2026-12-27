<?php

declare(strict_types=1);

namespace App\Services\MedicalEvents;

use App\Classes\eHealth\EHealth;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\Person\Person;
use App\Policies\DeviceRequestRequestPolicy;
use App\Repositories\Repository;
use App\Services\Dictionary\Collections\BasicDictionaryCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DeviceRequestLifecycleService
{
    public function authorizeAction(LegalEntity $legalEntity, string $scope, ?string $employeeUuid = null): Employee
    {
        $user = Auth::user();
        abort_unless($legalEntity->is(legalEntity()), 404);
        Gate::authorize('perform', [DeviceRequestRequest::class, $scope]);

        $employee = app(DeviceRequestRequestPolicy::class)->employee($user, $scope, $employeeUuid);
        abort_unless($employee !== null, 404);

        return $employee;
    }

    /** Read every page; incomplete configurations must not change prescribing rules. */
    public function collectPages(callable $fetch): array
    {
        $items = [];
        $page = 1;
        do {
            $response = $fetch($page++);
            $paging = $response->getPaging();
            if (!isset($paging['page_number'], $paging['total_pages'])
                || (int) $paging['page_number'] !== $page - 1) {
                $this->invalid('configuration', __('device-requests.validation.configuration_incomplete'));
            }
            foreach ($response->getData() as $item) {
                $items[] = $item;
            }
        } while ($response->isNotLast());

        return $items;
    }

    public function dictionary(string $name): array
    {
        $rows = EHealth::dictionary()->getMany(['name' => $name, 'is_active' => true])->getData();
        if ($rows === []) {
            return [];
        }

        return BasicDictionaryCollection::make($rows)->byName($name)->flattenedChildValues()->all();
    }

    public function authMethods(Person $person): array
    {
        return EHealth::person()->getAuthMethods($person->uuid)->getData();
    }

    public function program(string $id, bool $requireActive = true): array
    {
        $program = EHealth::medicalProgram()->asMis()->getById($id)->getData();
        if (($program['id'] ?? '') !== $id || ($program['type'] ?? '') !== 'DEVICE'
            || ($requireActive && !($program['is_active'] ?? false))) {
            $this->invalid('program_id', __('device-requests.validation.program_unavailable'));
        }

        return $program;
    }

    public function details(Person $person, string $id): array
    {
        Validator::make(['id' => $id], ['id' => 'required|uuid'])->validate();

        return EHealth::deviceRequest()->getById($person->uuid, $id)->getData();
    }

    public function actionContent(Person $person, LegalEntity $legalEntity, string $id, string $action, string $reason, string $text): array
    {
        abort_unless(in_array($action, ['revoke', 'mark_in_error'], true), 404);
        $this->authorizeAction($legalEntity, 'device_request:'.$action);
        $remote = $this->details($person, $id);
        $this->assertTransition($remote, $action);
        if (data_get($remote, 'requester_legal_entity.identifier.value') !== $legalEntity->uuid) {
            abort(403);
        }
        $dictionary = $action === 'revoke' ? 'device_request_revoke_reasons' : 'device_request_mark_in_error_reasons';
        if (!array_key_exists($reason, $this->dictionary($dictionary)) || ($action === 'mark_in_error' && trim($text) === '')) {
            $this->invalid('reason', __('device-requests.validation.action_reason_required'));
        }
        $remote['status'] = $action === 'revoke' ? 'revoked' : 'entered_in_error';
        $remote['status_reason'] = ['coding' => [['system' => $dictionary, 'code' => $reason]]];
        if (trim($text) !== '') {
            $remote['status_reason']['text'] = trim($text);
        }

        return $remote;
    }

    public function assertTransition(array $remote, string $action): void
    {
        $status = $remote['status'] ?? '';
        if (($action === 'revoke' || $action === 'complete' || $action === 'resend') && $status !== 'active') {
            $this->invalid('status', __('device-requests.validation.active_request_required'));
        }
        if ($action === 'complete' && isset($remote['quantity'])) {
            $this->invalid('quantity', __('device-requests.validation.complete_without_quantity'));
        }
        if ($action === 'mark_in_error' && in_array($status, ['entered-in-error', 'entered_in_error'], true)) {
            $this->invalid('status', __('device-requests.validation.already_entered_in_error'));
        }
    }

    public function submitAction(Person $person, LegalEntity $legalEntity, string $id, string $action, ?string $signedData = null): array
    {
        abort_unless(in_array($action, ['complete', 'revoke', 'mark_in_error'], true), 404);
        $this->authorizeAction($legalEntity, 'device_request:'.$action);
        $remote = $this->details($person, $id);
        $this->assertTransition($remote, $action);
        abort_unless(data_get($remote, 'requester_legal_entity.identifier.value') === $legalEntity->uuid, 403);
        $api = EHealth::deviceRequest();
        $response = match ($action) {
            'complete' => $api->complete($person->uuid, $id),
            'revoke' => $api->revoke($person->uuid, $id, ['signed_data' => $signedData]),
            'mark_in_error' => $api->markInError($person->uuid, $id, ['signed_data' => $signedData]),
        };
        app(EHealthJobResolver::class)->resolve($response->getData());
        $remote = $this->details($person, $id);
        $expected = ['complete' => 'completed', 'revoke' => 'revoked', 'mark_in_error' => 'entered-in-error'][$action];
        if (str_replace('_', '-', $remote['status']) !== $expected) {
            $this->invalid('status', __('device-requests.validation.transition_unconfirmed'));
        }
        if (DeviceRequestRequest::whereUuid($id)->wherePersonId($person->id)->exists()
            || Employee::whereUuid(data_get($remote, 'requester.identifier.value'))->exists()) {
            $this->sync($person, $remote);
        }

        return $remote;
    }

    public function resendOnce(Person $person, LegalEntity $legalEntity, string $id, bool $phoneConfirmed, string $confirmedPhone): void
    {
        $this->authorizeAction($legalEntity, 'device_request:resend');
        Validator::make(['id' => $id], ['id' => 'required|uuid'])->validate();
        $response = EHealth::deviceRequest()->getById($person->uuid, $id);
        $remote = $response->getData();
        $this->assertTransition($remote, 'resend');
        $method = $response->getUrgent()['authentication_method_current'] ?? [];
        if ($method === []) {
            $methods = $this->authMethods($person);
            $method = collect($methods)->firstWhere('id', $remote['inform_with'] ?? null)
                ?? collect($methods)->firstWhere('type', 'OTP') ?? [];
        }
        if (!$phoneConfirmed || empty($method['phone_number']) || $confirmedPhone !== $method['phone_number']) {
            $this->invalid('phoneConfirmed', __('device-requests.validation.sms_phone_required'));
        }
        $claimed = DB::table('device_request_sms_resends')->insertOrIgnore([
            'device_request_uuid' => $id, 'person_uuid' => $person->uuid, 'attempted_at' => now(),
        ]);
        if ($claimed !== 1) {
            $this->invalid('sms', __('device-requests.validation.sms_already_attempted'));
        }
        try {
            $result = EHealth::deviceRequest()->resendSms($person->uuid, $id)->getData();
            app(EHealthJobResolver::class)->resolve($result);
            DB::table('device_request_sms_resends')->where('device_request_uuid', $id)->update(['confirmed_at' => now()]);
            DeviceRequestRequest::whereUuid($id)->wherePersonId($person->id)->update(['sms_resent_at' => now()]);
        } catch (\App\Exceptions\EHealth\EHealthValidationException $exception) {
            // An explicit rejection is safe to retry. Timeouts/transport failures retain the claim.
            DB::table('device_request_sms_resends')->where('device_request_uuid', $id)->delete();
            throw $exception;
        } catch (\App\Exceptions\EHealth\EHealthResponseException $exception) {
            if ($exception->response->status() < 500) {
                DB::table('device_request_sms_resends')->where('device_request_uuid', $id)->delete();
            }
            throw $exception;
        }
    }

    public function sync(Person $person, array $remote): DeviceRequestRequest
    {
        $existing = DeviceRequestRequest::whereUuid($remote['id'])->wherePersonId($person->id)->first();
        $employeeId = $existing?->employeeId ?? Employee::whereUuid(data_get($remote, 'requester.identifier.value'))->value('id');
        if (!$employeeId) {
            $this->invalid('requester', __('device-requests.validation.requester_not_synced'));
        }

        return DeviceRequestRequest::updateOrCreate(['uuid' => $remote['id'], 'person_id' => $person->id], [
            'employeeId' => $employeeId,
            'deviceId' => data_get($remote, 'code_reference.identifier.value', data_get($remote, 'code.coding.0.code', '')),
            'status' => $remote['status'], 'requestNumber' => $remote['requisition'] ?? null,
            'quantity' => data_get($remote, 'quantity.value'), 'remoteDetails' => $remote,
        ]);
    }

    public function printoutHtml(Person $person, string $id): string
    {
        Validator::make(['id' => $id], ['id' => 'required|uuid'])->validate();
        $response = EHealth::deviceRequest()->getById($person->uuid, $id);
        $remote = $response->getData();
        abort_if(empty($remote['requisition']), 409);
        $programId = data_get($remote, 'program.identifier.value');
        $program = $programId ? $this->program($programId, false) : [];
        $urgent = $response->getUrgent();
        if ($programId && !in_array(data_get($urgent, 'authentication_method_current.type'), ['OTP', 'THIRD_PERSON'], true) && empty($urgent['verification_code'])) {
            $this->invalid('printout', __('device-requests.validation.print_code_unavailable'));
        }
        $generator = new \Picqer\Barcode\BarcodeGeneratorPNG();
        $barcode = base64_encode($generator->getBarcode($remote['requisition'], $generator::TYPE_CODE_128_A, 2, 50));

        return view('livewire.device-request.printout', [
            'record' => $remote, 'person' => $person, 'barcode' => $barcode,
            'urgent' => $urgent, 'program' => $program,
        ])->render();
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

}

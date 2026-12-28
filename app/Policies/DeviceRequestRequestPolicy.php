<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Employee\Employee;
use App\Models\User;
use App\Repositories\Repository;
use Illuminate\Auth\Access\Response;

class DeviceRequestRequestPolicy
{
    public function viewAny(User $user): Response
    {
        return $this->perform($user, 'device_request:read');
    }

    public function create(User $user): Response
    {
        return $this->perform($user, 'device_request:write');
    }

    /**
     * Determine whether the user can revoke a device request that is no longer needed.
     *
     * @param  User  $user
     * @return Response
     */
    public function revoke(User $user): Response
    {
        return $this->perform($user, 'device_request:revoke');
    }

    /**
     * Determine whether the user can mark a device request as entered in error.
     *
     * @param  User  $user
     * @return Response
     */
    public function markInError(User $user): Response
    {
        return $this->perform($user, 'device_request:mark_in_error');
    }

    /**
     * Determine whether the user can complete a device request.
     *
     * @param  User  $user
     * @return Response
     */
    public function complete(User $user): Response
    {
        return $this->perform($user, 'device_request:complete');
    }

    /**
     * Determine whether the user can send the patient the SMS about a device request again.
     *
     * @param  User  $user
     * @return Response
     */
    public function resendSms(User $user): Response
    {
        return $this->perform($user, 'device_request:resend');
    }

    /**
     * Determine whether the user can view the dispenses of a device request.
     *
     * @param  User  $user
     * @return Response
     */
    public function viewDispenses(User $user): Response
    {
        return $this->perform($user, 'device_dispense:read');
    }

    public function perform(User $user, string $scope): Response
    {
        $legalEntity = legalEntity();
        $allowed = $legalEntity !== null
            && in_array($scope, ['device_request:read', 'device_request:write', 'device_request:revoke',
                'device_request:complete', 'device_request:mark_in_error', 'device_request:resend', 'device_dispense:read'], true)
            && (int) getPermissionsTeamId() === (int) $legalEntity->id
            && $user->can($scope)
            && $this->employee($user, $scope) !== null;

        return $allowed ? Response::allow() : Response::denyAsNotFound();
    }

    public function employee(User $user, string $scope, ?string $employeeUuid = null): ?Employee
    {
        $types = $scope === 'device_request:write'
            ? ['DOCTOR', 'SPECIALIST']
            : ['DOCTOR', 'SPECIALIST', 'ASSISTANT', 'MED_COORDINATOR', 'MED_ADMIN'];

        return Repository::employee()->activeForLegalEntity($user, legalEntity(), $types, $employeeUuid);
    }
}

<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

class MedicationRequestRequestPolicy
{
    /**
     * Determine whether the user can find a medication request by its number in the pharmacy.
     *
     * @param  User  $user
     * @return Response
     */
    public function searchInPharmacy(User $user): Response
    {
        if ($user->cannot('medication_request:read_pharm')) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can dispense the medication of a medication request.
     *
     * @param  User  $user
     * @return Response
     */
    public function dispense(User $user): Response
    {
        if ($user->cannot('medication_dispense:write') || $user->cannot('medication_dispense:process')) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }
}

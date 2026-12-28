<?php

declare(strict_types=1);

namespace App\Dto\ServiceRequest;

use App\Dto\EhealthMapping;
use App\Dto\Reference\Ehealth as ReferenceEhealth;
use App\Models\Employee\Employee;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Payload for taking a service request into work in the format expected by the eHealth API: the employee, the division
 * and the legal entity that provide the service. Read by index, since a property path would call the relation methods
 * of the model.
 */
#[Map(source: Employee::class)]
class EhealthUse
{
    use EhealthMapping;

    #[Map(source: '[uuid]', transform: [ReferenceEhealth::class, 'employee'])]
    public ReferenceEhealth $usedByEmployee;

    #[Map(source: '[uuid]', transform: [self::class, 'division'])]
    public ?ReferenceEhealth $usedByDivision = null;

    #[Map(source: '[uuid]', transform: [self::class, 'legalEntity'])]
    public ?ReferenceEhealth $usedByLegalEntity = null;

    #[Map(if: false)]
    public ?ReferenceEhealth $program = null;

    /**
     * Set the medical program the service is provided under.
     *
     * @param  string|null  $programUuid  Null when the service request has no program
     * @return self
     */
    public function withProgram(?string $programUuid): self
    {
        $this->program = $programUuid === null ? null : ReferenceEhealth::medicalProgram($programUuid);

        return $this;
    }

    /**
     * Reference to the division the employee works in, null when the employee has no division.
     *
     * @param  string  $employeeUuid
     * @param  Employee  $employee
     * @return ReferenceEhealth|null
     */
    public static function division(string $employeeUuid, Employee $employee): ?ReferenceEhealth
    {
        $divisionUuid = $employee->divisionUuid ?: $employee->division?->uuid;

        return $divisionUuid ? ReferenceEhealth::division($divisionUuid) : null;
    }

    /**
     * Reference to the legal entity the employee works in.
     *
     * @param  string  $employeeUuid
     * @param  Employee  $employee
     * @return ReferenceEhealth|null
     */
    public static function legalEntity(string $employeeUuid, Employee $employee): ?ReferenceEhealth
    {
        $legalEntityUuid = $employee->legalEntityUuid ?: $employee->legalEntity?->uuid;

        return $legalEntityUuid ? ReferenceEhealth::legalEntity($legalEntityUuid) : null;
    }
}

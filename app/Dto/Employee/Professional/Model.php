<?php

declare(strict_types=1);

namespace App\Dto\Employee\Professional;

use App\Classes\eHealth\Api\Responses\Collections\EmployeeProfessionalDetails;
use App\Dto\Employee\Education\Model as EducationData;
use App\Dto\Employee\Qualification\Model as QualificationData;
use App\Dto\Employee\ScienceDegree\Model as ScienceDegreeData;
use App\Dto\Employee\Speciality\Model as SpecialityData;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\IsNotNull;
use Symfony\Component\ObjectMapper\Transform\MapCollection;

/**
 * Professional block of validated Get Employee details mapped to nested DTOs.
 * A section is mapped only when present: an absent section stays uninitialized and keeps the stored rows,
 * an empty section removes them.
 */
#[Map(source: EmployeeProfessionalDetails::class)]
class Model
{
    /** @var list<EducationData> */
    #[Map(source: '[educations]', if: new IsNotNull(), transform: new MapCollection(targetClass: EducationData::class))]
    public array $educations;

    /** @var list<SpecialityData> */
    #[Map(source: '[specialities]', if: new IsNotNull(), transform: new MapCollection(targetClass: SpecialityData::class))]
    public array $specialities;

    /** @var list<QualificationData> */
    #[Map(source: '[qualifications]', if: new IsNotNull(), transform: new MapCollection(targetClass: QualificationData::class))]
    public array $qualifications;

    /** @var list<ScienceDegreeData> At most one degree. */
    #[Map(source: '[science_degree]', if: new IsNotNull(), transform: new MapCollection(targetClass: ScienceDegreeData::class))]
    public array $scienceDegrees;
}

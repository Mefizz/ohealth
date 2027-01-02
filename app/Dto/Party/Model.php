<?php

declare(strict_types=1);

namespace App\Dto\Party;

use App\Classes\eHealth\Api\Responses\Collections\EmployeePartyDetails;
use App\Contracts\Dto\Model as ModelContract;
use App\Core\Arr;
use App\Dto\Condition\HasKey;
use App\Dto\Employee\Document\Model as DocumentData;
use App\Dto\Phone\Model as PhoneData;
use App\Models\Relations\Party;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\IsNotNull;
use Symfony\Component\ObjectMapper\Transform\MapCollection;

/**
 * Party of validated Get Employee details mapped to party attributes and nested document and phone DTOs.
 * Gender, no_tax_id, declaration counters, documents and phones are mapped only when present and not null:
 * an uninitialized property is left out of the model attributes and keeps the stored value.
 * Second name, about_myself and working_experience are mapped when present: null clears the stored value,
 * an absent key keeps it.
 */
#[Map(source: EmployeePartyDetails::class)]
class Model implements ModelContract
{
    #[Map(source: '[uuid]')]
    public string $uuid;

    #[Map(source: '[last_name]')]
    public string $lastName;

    #[Map(source: '[first_name]')]
    public string $firstName;

    #[Map(source: '[second_name]', if: new HasKey('second_name'))]
    public ?string $secondName;

    #[Map(source: '[birth_date]')]
    public string $birthDate;

    #[Map(source: '[gender]', if: new IsNotNull())]
    public string $gender;

    #[Map(source: '[tax_id]')]
    public string $taxId;

    #[Map(source: '[no_tax_id]', if: new IsNotNull())]
    public bool $noTaxId;

    #[Map(source: '[about_myself]', if: new HasKey('about_myself'))]
    public ?string $aboutMyself;

    #[Map(source: '[working_experience]', if: new HasKey('working_experience'))]
    public ?int $workingExperience;

    #[Map(source: '[verification_status]')]
    public string $verificationStatus;

    #[Map(source: '[declaration_count]', if: new IsNotNull())]
    public int $declarationCount;

    #[Map(source: '[declaration_limit]', if: new IsNotNull())]
    public int $declarationLimit;

    /** @var list<DocumentData> */
    #[Map(source: '[documents]', if: new IsNotNull(), transform: new MapCollection(targetClass: DocumentData::class))]
    public array $documents;

    /** @var list<PhoneData> */
    #[Map(source: '[phones]', if: new IsNotNull(), transform: new MapCollection(targetClass: PhoneData::class))]
    public array $phones;

    /**
     * @return Party Unsaved party with the mapped attributes, without documents and phones.
     */
    public function toModel(): Party
    {
        return new Party(Arr::toSnakeCase(Arr::except(get_object_vars($this), ['documents', 'phones'])));
    }
}

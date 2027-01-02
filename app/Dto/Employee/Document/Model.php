<?php

declare(strict_types=1);

namespace App\Dto\Employee\Document;

use App\Classes\eHealth\Api\Responses\Collections\EmployeeDetailsItem;
use App\Contracts\Dto\Model as ModelContract;
use App\Core\Arr;
use App\Models\Relations\Document as DocumentModel;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Party document of validated Get Employee details mapped to document attributes.
 */
#[Map(source: EmployeeDetailsItem::class)]
class Model implements ModelContract
{
    #[Map(source: '[type]')]
    public string $type;

    #[Map(source: '[number]')]
    public string $number;

    #[Map(source: '[issued_by]')]
    public ?string $issuedBy;

    #[Map(source: '[issued_at]')]
    public ?string $issuedAt;

    #[Map(source: '[expiration_date]')]
    public ?string $expirationDate;

    /**
     * @return DocumentModel Unsaved document with the mapped attributes.
     */
    public function toModel(): DocumentModel
    {
        return new DocumentModel(Arr::toSnakeCase(get_object_vars($this)));
    }
}

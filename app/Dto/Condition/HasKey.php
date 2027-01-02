<?php

declare(strict_types=1);

namespace App\Dto\Condition;

use Illuminate\Support\Collection;
use Symfony\Component\ObjectMapper\ConditionCallableInterface;

/**
 * Condition for #[Map]: the source collection has the key. A null value of the key is mapped.
 */
class HasKey implements ConditionCallableInterface
{
    /**
     * @param  string  $key  Key of the source collection.
     */
    public function __construct(protected string $key)
    {
    }

    /**
     * @param  mixed  $value
     * @param  object  $source
     * @param  object|null  $target
     * @return bool
     */
    public function __invoke(mixed $value, object $source, ?object $target): bool
    {
        return $source instanceof Collection && $source->has($this->key);
    }
}

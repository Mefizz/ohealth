<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Livewire\ServiceRequest\ServiceRequestIndex;

class ServiceRequestIndexFixture extends ServiceRequestIndex
{
    public function seedResults(array $rows): void
    {
        $this->searchResults = $rows;
        $this->hasSearched = true;
    }
}

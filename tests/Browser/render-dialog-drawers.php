<?php

declare(strict_types=1);

// Render the production drawer shells without booting database/API providers.
require dirname(__DIR__, 2).'/vendor/autoload.php';

use Illuminate\Config\Repository;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Facade;
use Illuminate\View\ViewServiceProvider;

$projectRoot = dirname(__DIR__, 2);
$app = new Application($projectRoot);
$app->instance('files', new Filesystem());
$app->instance('config', new Repository([
    'view' => [
        'paths' => [$projectRoot.'/resources/views'],
        'compiled' => $projectRoot.'/storage/framework/views',
    ],
]));
$app->register(EventServiceProvider::class);
$app->register(ViewServiceProvider::class);
$app->boot();
Facade::setFacadeApplication($app);

$fixtures = [];

// A form drawer with a search drawer stacked over it, as the drawers are nested on the pages.
foreach (['device'] as $kind) {
    $formState = 'showFormDrawer';
    $searchState = 'showSearchDrawer';
    $formTag = <<<'BLADE'
        <x-dialog-drawer
            id="form-drawer-right"
            x-model="showFormDrawer"
            maxWidth="4/5"
            zIndex="46"
            customWidth="w-full sm:w-[calc(80%-60px)]"
            overlayWidth="calc(80% - 30px)"
            onCloseClick="showFormDrawer = false"
        >
        BLADE;
    $searchTag = <<<'BLADE'
        <x-dialog-drawer
            id="search-drawer-right"
            x-model="showSearchDrawer"
            :stopClickPropagation="true"
            maxWidth="4/5"
            zIndex="48"
            customWidth="w-full sm:w-[calc(80%-30px)]"
            overlayWidth="80%"
            onCloseClick="showSearchDrawer = false"
        >
        BLADE;
    $source = <<<BLADE
        <div id="fixture" x-data="{
            $formState: false, $searchState: false,
            description: '', quantity: '', period: '', product: 'original',
            query: '', page: 1, showFilter: false
        }">
            <button id="start" @click="$formState = true">Open filled form</button>
            {$formTag}
                <input id="description" x-model="description" aria-label="Description">
                <input id="quantity" x-model="quantity" aria-label="Quantity">
                <input id="period" x-model="period" aria-label="Period">
                <span id="product" x-text="product"></span>
                <button id="reopen" @click="setTimeout(() => $searchState = true, 25)">Search again</button>
                <button id="close-form" @click="$formState = false">Close form</button>
            </x-dialog-drawer>
            {$searchTag}
                <input id="query" x-model="query" aria-label="Search">
                <button id="filter" @click="showFilter = !showFilter">Filters</button>
                <input id="filter-value" x-show="showFilter" aria-label="Filter">
                <button id="next" @click="page++">Next page</button>
                <span id="page" x-text="page"></span>
                <button id="select" @click="setTimeout(() => {
                    product = 'selected'; $searchState = false; $formState = true;
                }, 25)">Select result</button>
                <button id="cancel" @click="$searchState = false">Cancel</button>
            </x-dialog-drawer>
        </div>
        BLADE;

    $fixtures[$kind] = [
        'html' => Blade::render($source, [], true),
        'formState' => $formState,
        'searchState' => $searchState,
    ];
}

echo json_encode($fixtures, JSON_THROW_ON_ERROR);

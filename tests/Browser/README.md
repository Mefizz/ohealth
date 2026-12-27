# Drawer regression test

Install PHP dependencies with `composer install`, JavaScript dependencies with
`npm ci`, and Chromium with `npx playwright install chromium` (on Linux CI use
`npx playwright install --with-deps chromium`). Run `npm run test:drawers`.

Optional environment variables: `PHP_BINARY` selects the PHP executable;
`PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH` selects an already installed Chromium/Chrome.

The test renders the production `x-dialog-drawer` component: a form drawer and a search
drawer stacked over it, with synthetic form/search controls. It runs real Alpine UI and
focus in a headless browser. Reopening the search and selecting a result simulate
asynchronous server transitions.
No database, patient data or eHealth API access is required.

It checks repeated reopening, clicks, typing/Enter, filter toggles, pagination,
cancellation, Escape, backdrop dismissal, selection, retained form values, focus return
and subsequent parent dismissal. The backdrop and the uncovered drawer root are clicked
with a real mouse.

This is a component behavior test. Full Livewire hydration, API search results,
authorization, saving and KEP signing still require an authenticated application
session; they are not exercised by this fixture.

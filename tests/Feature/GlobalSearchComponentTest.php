<?php

it('renders the global search as a combobox without an inline type select', function () {
    $html = view('components.header.global-search', ['id' => 'search-test'])->render();

    expect($html)
        ->toContain('role="combobox"')
        ->toContain('aria-autocomplete="list"')
        ->toContain('syncPanelPosition()')
        ->toContain('header-global-search__panel')
        ->toContain('x-show="showHelperText"')
        ->toContain('historyEndpoint')
        ->toContain('historyCacheNamespace')
        ->toContain('canPersistRecentSearches')
        ->toContain('removeRecentSearch(suggestion.query)')
        ->not->toContain('recentSearchesKey')
        ->not->toContain('<select');

    $appScript = file_get_contents(resource_path('js/app.js'));

    expect($appScript)
        ->toContain('readRecentSearchSessionCache')
        ->toContain('writeRecentSearchSessionCache')
        ->toContain('edugames:recent-searches:v1:');
});

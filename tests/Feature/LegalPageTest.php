<?php

it('renders the legal page with the dashboard header structure', function (): void {
    $this->get('/uz/privacy')
        ->assertOk()
        ->assertSee(__('legal.updated_label'))
        ->assertSee(__('legal.version_label'))
        ->assertSee(\App\Support\LegalDocuments::version('privacy'))
        ->assertSee(__('legal.pages.privacy.title'))
        ->assertSee(__('legal.pages.privacy.description'))
        ->assertDontSee(__('legal.back_home'))
        ->assertDontSee(__('legal.need_help_title'));
});

<?php

it('lets the largest question set through the limit on posted fields', function (): void {
    $rails = parse_ini_file(dirname(__DIR__, 2).'/public/.user.ini');

    $largestStoredSet = 100;
    $fieldsOfOneQuestion = 27;
    $fieldsOfTheForm = 60;

    expect((int) ($rails['max_input_vars'] ?? 1000))
        ->toBeGreaterThanOrEqual($largestStoredSet * $fieldsOfOneQuestion + $fieldsOfTheForm)
        ->and($rails)->toMatchArray(['upload_max_filesize' => '10M', 'post_max_size' => '16M']);
});

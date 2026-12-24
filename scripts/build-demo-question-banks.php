<?php

declare(strict_types=1);

const DEMO_BANK_SOURCES = [
    'geografiya' => [
        'geo-{l}-landforms-rivers-medium',
        'geo-{l}-flags-countries-medium',
        'geo-{l}-countries-capitals-hard',
    ],
    'informatika' => [
        'it-{l}-computer-basics-medium',
        'it-{l}-internet-safety-medium',
        'it-{l}-coding-concepts-hard',
    ],
    'fizika' => ['science-{l}-forces-motion-hard'],
    'biologiya' => ['science-{l}-human-body-medium'],
];

const DEMO_BANK_LOCALES = ['en', 'ru', 'de', 'es'];

function failDemoBankBuild(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);
$banks = [];

foreach (DEMO_BANK_LOCALES as $locale) {
    foreach (DEMO_BANK_SOURCES as $source => $sets) {
        $bank = [];

        foreach ($sets as $set) {
            $path = 'database/official-sets/'.$locale.'/'.str_replace('{l}', $locale, $set).'.json';

            if (! is_file($root.'/'.$path)) {
                failDemoBankBuild('Missing source file: '.$path);
            }

            $data = json_decode((string) file_get_contents($root.'/'.$path), true, 512, JSON_THROW_ON_ERROR);

            foreach ($data['questions'] as $index => $item) {
                $question = trim((string) $item['prompt']);
                $correct = $item['correct_option'];

                if (! is_int($correct) || ! isset($item['options'][$correct])) {
                    failDemoBankBuild('Wrong correct_option index: '.$path.'#'.($index + 1));
                }

                if (isset($bank[$question])) {
                    failDemoBankBuild('Duplicate question in '.$locale.'/'.$source.': '.$question);
                }

                $bank[$question] = [
                    'question' => $question,
                    'answer' => $item['options'][$correct],
                    'options' => $item['options'],
                ];
            }
        }

        $banks['resources/data/tug-of-war-demo/questions/'.$locale.'/'.$source.'.json'] = json_encode(
            array_values($bank),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        )."\n";
    }
}

$stale = [];

foreach ($banks as $path => $json) {
    $file = $root.'/'.$path;

    if ($check) {
        if (! is_file($file) || file_get_contents($file) !== $json) {
            $stale[] = $path;
        }

        continue;
    }

    if (! is_dir(dirname($file)) && ! mkdir(dirname($file), 0755, true)) {
        failDemoBankBuild('Cannot create directory: '.dirname($path));
    }

    if (file_put_contents($file, $json) === false) {
        failDemoBankBuild('Cannot write: '.$path);
    }
}

if ($stale !== []) {
    failDemoBankBuild('Out of date: '.implode(', ', $stale));
}

echo ($check ? 'Checked ' : 'Wrote ').count($banks).' demo question banks.'.PHP_EOL;

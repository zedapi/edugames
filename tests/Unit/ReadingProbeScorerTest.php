<?php

use App\Services\Reading\ReadingPassageText;
use App\Services\Reading\ReadingProbeScorer;

function marks(array $states): array
{
    $marks = [];

    foreach ($states as $index => $state) {
        $marks[] = ['index' => $index, 'state' => $state];
    }

    return $marks;
}

it('scores five correct words of six in forty one seconds as seven and eighty three', function (): void {
    $score = (new ReadingProbeScorer)->score(
        marks(['correct', 'correct', 'error', 'correct', 'correct', 'correct']),
        20,
        41,
    );

    expect($score['words_read'])->toBe(6);
    expect($score['errors_count'])->toBe(1);
    expect($score['correct_count'])->toBe(5);
    expect($score['wcpm'])->toBe(7);
    expect($score['accuracy'])->toBe(83);
});

it('rounds both figures rather than cutting them off', function (): void {
    $score = (new ReadingProbeScorer)->score(marks(['correct', 'correct', 'error']), 20, 57);

    expect($score['accuracy'])->toBe(67);
    expect($score['wcpm'])->toBe(2);

    $longer = (new ReadingProbeScorer)->score(
        marks(array_fill(0, 10, 'correct')),
        20,
        57,
    );

    expect($longer['wcpm'])->toBe(11);
});

it('counts every passage word up to the last marked one as read', function (): void {
    $score = (new ReadingProbeScorer)->score([
        ['index' => 7, 'state' => 'correct'],
        ['index' => 1, 'state' => 'error'],
    ], 20, 60);

    expect($score['words_read'])->toBe(8);
    expect($score['errors_count'])->toBe(1);
    expect($score['correct_count'])->toBe(7);
});

it('lets a later mark replace the earlier one and drops a mark outside the passage', function (): void {
    $score = (new ReadingProbeScorer)->score([
        ['index' => 0, 'state' => 'error'],
        ['index' => 0, 'state' => 'correct'],
        ['index' => 99, 'state' => 'error'],
    ], 5, 60);

    expect($score['marks'])->toHaveCount(1);
    expect($score['words_read'])->toBe(1);
    expect($score['errors_count'])->toBe(0);
});

it('keeps a miscue label on an error only', function (): void {
    $score = (new ReadingProbeScorer)->score([
        ['index' => 0, 'state' => 'error', 'label' => 'omission'],
        ['index' => 1, 'state' => 'correct', 'label' => 'omission'],
        ['index' => 2, 'state' => 'error', 'label' => 'hesitation'],
    ], 5, 60);

    expect($score['marks'][0]['label'])->toBe('omission');
    expect($score['marks'][1]['label'])->toBeNull();
    expect($score['marks'][2]['label'])->toBeNull();
    expect($score['errors_count'])->toBe(2);
});

it('scores nothing when no word was marked', function (): void {
    $score = (new ReadingProbeScorer)->score([], 10, 30);

    expect($score['words_read'])->toBe(0);
    expect($score['wcpm'])->toBe(0);
    expect($score['accuracy'])->toBe(0);
});

it('numbers the same words the board renders', function (): void {
    $body = "Bir kuni quyon ormonga chiqdi.\n\n«Salom!» — dedi u.";

    expect(ReadingPassageText::wordCount($body))->toBe(8);
    expect(ReadingPassageText::words($body)[5])->toBe('«Salom!»');
    expect(ReadingPassageText::paragraphs($body))->toHaveCount(2);
    expect(ReadingPassageText::paragraphs($body)[1][1]['index'])->toBeNull();
});

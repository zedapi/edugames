<?php

use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Lessons\LessonAccess;
use App\Services\Lessons\LessonScenes;
use App\Services\Lessons\LessonValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\Support\MarkedLesson;
use Tests\Support\SceneLesson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.lessons.enabled', true);
    config()->set('edugames.lessons.open_slides', 4);
    EducationSubject::query()->updateOrCreate(['slug' => 'matematika'], ['code' => 'matematika', 'name' => 'Matematika']);
});

function sceneLessonCheck(?Closure $break = null): array
{
    return app(LessonValidator::class)->validate(SceneLesson::document($break));
}

function sceneLessonWith(array $scene): array
{
    return sceneLessonCheck(function (array &$l) use ($scene): void {
        $l['slides'][2]['scene'] = $scene;
        $l['slides'][2]['text'] = 'Bu yerda hisob yo\'q.';
        $l['slides'][2]['why'] = 'Shunday.';
    })['problems'];
}

function sceneLessonPage(bool $full): string
{
    MarkedLesson::store(SceneLesson::document());
    app()->instance(LessonAccess::class, new class($full) extends LessonAccess
    {
        public function __construct(private readonly bool $full) {}

        public function hasFull(?User $user): bool
        {
            return $this->full;
        }
    });

    return (string) test()->get('/uz/lessons/'.SceneLesson::SLUG.'/present')->assertOk()->getContent();
}

it('accepts a lesson with every live scene, build slides and cards', function (): void {
    expect(sceneLessonCheck())->toBe(['problems' => [], 'warnings' => [], 'unchecked' => []]);
});

it('accepts a lesson with fractions, decimals, squares, division and rounding', function (): void {
    expect(app(LessonValidator::class)->validate(SceneLesson::second()))->toBe(['problems' => [], 'warnings' => [], 'unchecked' => []]);
});

it('accepts every form of a scene at its edges', function (array $scene): void {
    expect(sceneLessonWith($scene))->toBe([]);
})->with([
    'one number in the frame' => [['type' => 'frame', 'a' => 20]],
    'a full frame' => [['type' => 'frame', 'a' => 10, 'b' => 10, 'sign' => '+']],
    'nothing is left' => [['type' => 'frame', 'a' => 10, 'b' => 10, 'sign' => '−']],
    'from the ten' => [['type' => 'frame', 'a' => 11, 'b' => 9, 'sign' => '−', 'way' => 'ten']],
    'the largest number' => [['type' => 'blocks', 'a' => 999]],
    'the largest total' => [['type' => 'blocks', 'a' => 1, 'b' => 998, 'sign' => '+']],
    'a hundred ticks' => [['type' => 'line', 'min' => 0, 'max' => 100, 'tick' => 1, 'label' => 10, 'from' => 100, 'jumps' => [-100, 1]]],
    'a whole of three parts' => [['type' => 'bar', 'model' => 'parts', 'known' => [1, 2, 3], 'ask' => 'whole', 'names' => ['A', 'B', 'D']]],
    'a part' => [['type' => 'bar', 'model' => 'parts', 'known' => [5], 'whole' => 6, 'ask' => 'part', 'names' => ['A', 'B']]],
    'a difference' => [['type' => 'bar', 'model' => 'more', 'a' => 3, 'b' => 9, 'ask' => 'by', 'names' => ['A', 'B']]],
    'the largest heap' => [['type' => 'share', 'total' => 36, 'plates' => 4, 'item' => 'candy']],
    'the longest pencil' => [['type' => 'ruler', 'from' => 2, 'to' => 12, 'max' => 12, 'way' => 'zero']],
    'a pencil at 0' => [['type' => 'ruler', 'from' => 0, 'to' => 2, 'max' => 6, 'way' => 'count']],
    'a full pan' => [['type' => 'scale', 'left' => [10, 'x'], 'right' => [20]]],
    'an empty pan' => [['type' => 'scale', 'left' => [1, 1], 'right' => ['x']]],
    'hidden end' => [['type' => 'clock', 'from' => '8:30', 'to' => '9:15', 'ask' => 'end']],
    'past 12' => [['type' => 'clock', 'from' => '12:55', 'to' => '1:00']],
    'three hours' => [['type' => 'clock', 'from' => '11:30', 'to' => '2:30']],
    'no small unit' => [['type' => 'places', 'big' => 9, 'small' => 0, 'units' => 't kg']],
    'three strips to shade' => [['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 2, 'k' => 1], ['n' => 12, 'k' => 0], ['n' => 12, 'k' => 12]], 'ask' => 'shade']],
    'nine things in a piece' => [['type' => 'parts', 'shape' => 'circle', 'rows' => [['n' => 4, 'k' => 4]], 'ask' => 'shade', 'of' => 36]],
    'a whole strip is made' => [['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 5, 'k' => 0, 'more' => 5]], 'ask' => 'add']],
    'everything is taken' => [['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 5, 'k' => 5, 'less' => 5]], 'ask' => 'take']],
    'one square' => [['type' => 'hundred', 'a' => '0,01']],
    'equal decimals' => [['type' => 'hundred', 'a' => '0,5', 'b' => '0,50']],
    'the largest grid' => [['type' => 'grid', 'w' => 12, 'h' => 10, 'show' => 'around', 'unit' => 'm']],
    'the smallest grid' => [['type' => 'grid', 'w' => 1, 'h' => 1, 'show' => 'area']],
    'the longest division' => [['type' => 'division', 'a' => 9999, 'b' => 2]],
    'the middle of a thousand' => [['type' => 'round', 'n' => 36500, 'to' => 1000]],
]);

it('refuses a scene that cannot be drawn', function (array $scene, string $problem): void {
    expect(implode("\n", sceneLessonWith($scene)))->toStartWith($problem);
})->with([
    'unknown type' => [['type' => 'abacus'], 'slides.2.scene.type: must be one of '.implode(', ', LessonScenes::LIVE).' on this slide'],
    'group scene to build' => [['type' => 'pile', 'total' => 14, 'item' => 'apple'], 'slides.2.scene.type: must be one of '.implode(', ', LessonScenes::LIVE).' on this slide'],
    'unknown field' => [['type' => 'frame', 'a' => 8, 'colour' => 'red'], 'slides.2.scene.colour: is unknown'],
    'missing number' => [['type' => 'frame', 'b' => 8, 'sign' => '+'], 'slides.2.scene.a: is missing'],
    'number as text' => [['type' => 'frame', 'a' => '8'], 'slides.2.scene.a: must be a whole number from 1 to 20'],
    'sign without b' => [['type' => 'frame', 'a' => 8, 'sign' => '+'], 'slides.2.scene: b and sign must stand together'],
    'b without sign' => [['type' => 'blocks', 'a' => 8, 'b' => 3], 'slides.2.scene: b and sign must stand together'],
    'hyphen for minus' => [['type' => 'frame', 'a' => 8, 'b' => 3, 'sign' => '-'], 'slides.2.scene.sign: must be "+" or "−"'],
    'total past two frames' => [['type' => 'frame', 'a' => 15, 'b' => 6, 'sign' => '+'], 'slides.2.scene: the total must be at most 20'],
    'below zero' => [['type' => 'frame', 'a' => 5, 'b' => 6, 'sign' => '−'], 'slides.2.scene: b must be at most a'],
    'way in a sum' => [['type' => 'frame', 'a' => 12, 'b' => 6, 'sign' => '+', 'way' => 'ten'], 'slides.2.scene.way: needs a difference from more than 10'],
    'way inside ten' => [['type' => 'frame', 'a' => 10, 'b' => 6, 'sign' => '−', 'way' => 'ten'], 'slides.2.scene.way: needs a difference from more than 10'],
    'total past the blocks' => [['type' => 'blocks', 'a' => 999, 'b' => 1, 'sign' => '+'], 'slides.2.scene: the total must be at most 999'],
    'line that ends before it starts' => [['type' => 'line', 'min' => 10, 'max' => 10, 'tick' => 1, 'label' => 1, 'from' => 10, 'jumps' => [1]], 'slides.2.scene.max: must lie a whole number of ticks after min'],
    'line cut inside a tick' => [['type' => 'line', 'min' => 0, 'max' => 11, 'tick' => 2, 'label' => 2, 'from' => 0, 'jumps' => [2]], 'slides.2.scene.max: must lie a whole number of ticks after min'],
    'crowded line' => [['type' => 'line', 'min' => 0, 'max' => 101, 'tick' => 1, 'label' => 10, 'from' => 0, 'jumps' => [2]], 'slides.2.scene.tick: at most 100 parts can be drawn'],
    'numbers between ticks' => [['type' => 'line', 'min' => 0, 'max' => 20, 'tick' => 2, 'label' => 5, 'from' => 0, 'jumps' => [2]], 'slides.2.scene.label: must be a whole number of ticks inside the line'],
    'start between ticks' => [['type' => 'line', 'min' => 0, 'max' => 20, 'tick' => 2, 'label' => 2, 'from' => 1, 'jumps' => [2]], 'slides.2.scene.from: must be a tick of the line'],
    'jump past the end' => [['type' => 'line', 'min' => 0, 'max' => 20, 'tick' => 1, 'label' => 5, 'from' => 15, 'jumps' => [4, 2]], 'slides.2.scene.jumps.1: lands on 21, which is not a tick of the line'],
    'empty jump' => [['type' => 'line', 'min' => 0, 'max' => 20, 'tick' => 1, 'label' => 5, 'from' => 15, 'jumps' => [0]], 'slides.2.scene.jumps.0: must not be 0'],
    'question the model does not ask' => [['type' => 'bar', 'model' => 'times', 'one' => 4, 'times' => 3, 'ask' => 'by', 'names' => ['A', 'B']], 'slides.2.scene.ask: times asks second or both'],
    'field of another model' => [['type' => 'bar', 'model' => 'more', 'a' => 4, 'by' => 3, 'one' => 3, 'ask' => 'second', 'names' => ['A', 'B']], 'slides.2.scene: more that asks second needs exactly a, by'],
    'absent field of the model' => [['type' => 'bar', 'model' => 'parts', 'known' => [4], 'ask' => 'part', 'names' => ['A', 'B']], 'slides.2.scene: parts that asks part needs exactly known, whole'],
    'names against parts' => [['type' => 'bar', 'model' => 'parts', 'known' => [4, 5], 'ask' => 'whole', 'names' => ['A', 'B', 'D']], 'slides.2.scene.names: must hold 2 names here'],
    'one part alone' => [['type' => 'bar', 'model' => 'parts', 'known' => [4], 'ask' => 'whole', 'names' => ['A', 'B']], 'slides.2.scene.known: a whole needs two or three parts'],
    'whole below its parts' => [['type' => 'bar', 'model' => 'parts', 'known' => [4, 5], 'whole' => 9, 'ask' => 'part', 'names' => ['A', 'B', 'D']], 'slides.2.scene.whole: must be greater than its known parts'],
    'heap that does not divide' => [['type' => 'share', 'total' => 13, 'plates' => 4, 'item' => 'apple'], 'slides.2.scene.total: must be a multiple of plates'],
    'one thing on a plate' => [['type' => 'share', 'total' => 6, 'plates' => 6, 'item' => 'apple'], 'slides.2.scene.total: each plate must get 2 to 9'],
    'crowded plate' => [['type' => 'share', 'total' => 36, 'plates' => 2, 'item' => 'apple'], 'slides.2.scene.total: each plate must get 2 to 9'],
    'thing nobody drew' => [['type' => 'share', 'total' => 6, 'plates' => 3, 'item' => 'pear'], 'slides.2.scene.item: must be "apple" or "flower" or "walnut" or "candy"'],
    'short pencil' => [['type' => 'ruler', 'from' => 3, 'to' => 4, 'max' => 9, 'way' => 'count'], 'slides.2.scene.to: must be 2 to 10 more than from'],
    'pencil past the ruler' => [['type' => 'ruler', 'from' => 3, 'to' => 10, 'max' => 9, 'way' => 'count'], 'slides.2.scene.max: must not be below to'],
    'nothing to push' => [['type' => 'ruler', 'from' => 0, 'to' => 4, 'max' => 9, 'way' => 'zero'], 'slides.2.scene.from: must be at least 1'],
    'crowded pan' => [['type' => 'scale', 'left' => [11, 10], 'right' => [18, 'x']], 'slides.2.scene.left: at most 20 cubes lie in a pan'],
    'two unknowns' => [['type' => 'scale', 'left' => [5, 'x'], 'right' => [7, 'x']], 'slides.2.scene: only one x may stand in the two pans'],
    'sign on a build slide' => [['type' => 'scale', 'left' => [5], 'right' => [7]], 'slides.2.scene: needs an x on a build slide'],
    'one cube on a build slide' => [['type' => 'scale', 'left' => [5], 'right' => [4, 'x']], 'slides.2.scene: x must be 2 to 10, is 1'],
    'x below zero' => [['type' => 'scale', 'left' => [5], 'right' => [7, 'x']], 'slides.2.scene: x must be 2 to 10, is -2'],
    'another letter' => [['type' => 'scale', 'left' => [5], 'right' => ['y']], 'slides.2.scene.right.0: must be a whole number from 1 to 20 or "x"'],
    'time between marks' => [['type' => 'clock', 'from' => '8:32', 'to' => '9:00'], 'slides.2.scene.from: is not in the allowed form'],
    'hour past 12' => [['type' => 'clock', 'from' => '8:30', 'to' => '13:00'], 'slides.2.scene.to: is not in the allowed form'],
    'hidden end without an end' => [['type' => 'clock', 'from' => '8:30', 'ask' => 'end'], 'slides.2.scene.ask: needs to, on a build slide'],
    'far time' => [['type' => 'clock', 'from' => '8:30', 'to' => '11:35'], 'slides.2.scene.to: must be within 3 hours after from'],
    'time that stands' => [['type' => 'clock', 'from' => '8:30', 'to' => '8:30'], 'slides.2.scene.to: must be within 3 hours after from'],
    'question on a build slide' => [['type' => 'clock', 'from' => '8:30'], 'slides.2.scene.to: is missing, only think, explain and steps slides may ask for the time'],
    'units of two kinds' => [['type' => 'places', 'big' => 3, 'small' => 50, 'units' => 'kg m'], 'slides.2.scene.units: must be "kg g" or "km m" or "t kg"'],
    'no difference' => [['type' => 'bar', 'model' => 'more', 'a' => 4, 'b' => 4, 'ask' => 'by', 'names' => ['A', 'B']], 'slides.2.scene.b: must differ from a'],
    'too many pieces' => [['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 13, 'k' => 1]], 'ask' => 'shade'], 'slides.2.scene.rows.0.n: must be a whole number from 2 to 12'],
    'more pieces than there are' => [['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 6, 'k' => 4, 'more' => 3]], 'ask' => 'add'], 'slides.2.scene.rows.0: k and more must be at most n'],
    'more taken than shaded' => [['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 6, 'k' => 2, 'less' => 3]], 'ask' => 'take'], 'slides.2.scene.rows.0.less: must be at most k'],
    'a sum of one fraction' => [['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 6, 'k' => 2]], 'ask' => 'add'], 'slides.2.scene.rows.0.more: is needed to add'],
    'a taken piece in a sum' => [['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 6, 'k' => 2, 'more' => 1, 'less' => 1]], 'ask' => 'add'], 'slides.2.scene.rows.0.less: is allowed only to take'],
    'one fraction to compare' => [['type' => 'parts', 'shape' => 'circle', 'rows' => [['n' => 6, 'k' => 2]], 'ask' => 'compare'], 'slides.2.scene.rows: compare needs exactly 2'],
    'nothing to shade' => [['type' => 'parts', 'shape' => 'circle', 'rows' => [['n' => 6, 'k' => 0]], 'ask' => 'shade'], 'slides.2.scene.rows: at least one piece must be shaded'],
    'things that do not share out' => [['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 4, 'k' => 1]], 'ask' => 'shade', 'of' => 14], 'slides.2.scene.of: must give each of the 4 pieces 1 to 9 things'],
    'a crowded piece' => [['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 3, 'k' => 1]], 'ask' => 'shade', 'of' => 30], 'slides.2.scene.of: must give each of the 3 pieces 1 to 9 things'],
    'things to compare' => [['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 3, 'k' => 1], ['n' => 4, 'k' => 1]], 'ask' => 'compare', 'of' => 12], 'slides.2.scene.of: is allowed only to shade one row'],
    'decimal with a point' => [['type' => 'hundred', 'a' => '0.3'], 'slides.2.scene.a: is not in the allowed form'],
    'decimal that is nothing' => [['type' => 'hundred', 'a' => '0,3', 'b' => '0,00'], 'slides.2.scene.b: is not in the allowed form'],
    'three figures after the comma' => [['type' => 'hundred', 'a' => '0,325'], 'slides.2.scene.a: is not in the allowed form'],
    'a grid too wide' => [['type' => 'grid', 'w' => 13, 'h' => 2, 'show' => 'area'], 'slides.2.scene.w: must be a whole number from 1 to 12'],
    'a unit the grid does not know' => [['type' => 'grid', 'w' => 3, 'h' => 2, 'show' => 'area', 'unit' => 'sm'], 'slides.2.scene.unit: must be "cm" or "m" or "dm"'],
    'division by one' => [['type' => 'division', 'a' => 306, 'b' => 1], 'slides.2.scene.b: must be a whole number from 2 to 9'],
    'a round number' => [['type' => 'round', 'n' => 700, 'to' => 100], 'slides.2.scene.n: is round already'],
    'rounding to fifty' => [['type' => 'round', 'n' => 682, 'to' => 50], 'slides.2.scene.to: must be 10 or 100 or 1000'],
]);

it('compares a scene with the calculations of its slide', function (array $scene, array $fits, array $fails): void {
    $problems = fn (string $calculation): array => app(LessonScenes::class)->problems(['kind' => 'build', 'scene' => $scene], [$calculation], 'scene');

    foreach ($fits as $calculation) {
        expect($problems($calculation))->toBe([], $calculation);
    }

    foreach ($fails as $calculation) {
        expect($problems($calculation))->toHaveCount(1, $calculation)
            ->and($problems($calculation)[0])->toStartWith('scene: no calculation on the slide is ');
    }
})->with([
    'a sum of fractions' => [
        ['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 9, 'k' => 2, 'more' => 5]], 'ask' => 'add'],
        ['2/9 + 5/9 = 7/9', '7/9 = 2/9 + 5/9', '5/9 + 2/9 = 7/9'],
        ['2/9 + 4/9 = 6/9', '12/9 + 5/9 = 17/9', '2/9 + 5/90 = ?', '2 + 5 = 7', '7/9 − 5/9 = 2/9'],
    ],
    'a difference of fractions' => [
        ['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 9, 'k' => 8, 'less' => 3]], 'ask' => 'take'],
        ['8/9 − 3/9 = 5/9'],
        ['3/9 − 8/9 = ?', '8/9 − 3/8 = ?', '8 − 3 = 5'],
    ],
    'two fractions' => [
        ['type' => 'parts', 'shape' => 'circle', 'rows' => [['n' => 4, 'k' => 1], ['n' => 7, 'k' => 1]], 'ask' => 'compare'],
        ['1/4 > 1/7', '1/7 < 1/4'],
        ['1/4 < 1/7', '1/4 > 1/17', '11/4 > 1/7', '1/4 > 1/6', '4 < 7'],
    ],
    'two equal fractions' => [
        ['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 3, 'k' => 1], ['n' => 6, 'k' => 2]], 'ask' => 'compare'],
        ['1/3 = 2/6', '2/6 = 1/3'],
        ['1/3 > 2/6', '1/3 = 2/60'],
    ],
    'a shaded fraction' => [
        ['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 5, 'k' => 3]], 'ask' => 'shade'],
        ['3/5 < 1'],
        ['5/3 > 1', '13/5 > 1'],
    ],
    'one share of a number' => [
        ['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 5, 'k' => 1]], 'ask' => 'shade', 'of' => 20],
        ['20 : 5 = 4'],
        ['120 : 5 = 24', '20 : 4 = 5', '20 − 5 = 15'],
    ],
    'some shares of a number' => [
        ['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 5, 'k' => 3]], 'ask' => 'shade', 'of' => 20],
        ['20 : 5 · 3 = 12'],
        ['20 : 5 · 2 = 8', '20 : 5 = 4'],
    ],
    'two decimals' => [
        ['type' => 'hundred', 'a' => '0,8', 'b' => '0,35'],
        ['0,8 > 0,35', '0,35 < 0,8'],
        ['0,8 < 0,35', '0,8 > 0,3', '0,80 > 0,35', '80 > 35'],
    ],
    'equal decimals' => [
        ['type' => 'hundred', 'a' => '0,4', 'b' => '0,40'],
        ['0,4 = 0,40'],
        ['0,4 < 0,40'],
    ],
    'an area' => [
        ['type' => 'grid', 'w' => 8, 'h' => 3, 'show' => 'area'],
        ['8 · 3 = 24', '3 · 8 = 24'],
        ['18 · 3 = 54', '(8 + 3) · 2 = 22', '8 · 3 · 2 = 48'],
    ],
    'the way round' => [
        ['type' => 'grid', 'w' => 8, 'h' => 3, 'show' => 'around'],
        ['(8 + 3) · 2 = 22', '8 + 3 + 8 + 3 = 22', '2 · (3 + 8) = 22', '8 · 2 + 3 · 2 = 22'],
        ['8 · 3 = 24', '8 + 3 = 11'],
    ],
    'a division' => [
        ['type' => 'division', 'a' => 812, 'b' => 4],
        ['812 : 4 = 203'],
        ['812 : 7 = 116', '1824 : 4 = 456', '24 : 4 = 6'],
    ],
    'a distance to a round number' => [
        ['type' => 'round', 'n' => 268, 'to' => 100],
        ['300 − 268 = 32', '268 − 200 = 68'],
        ['300 − 260 = 40', '400 − 268 = 132'],
    ],
]);

it('refuses a lesson whose slides do not fit their scenes', function (Closure $break, string $problem): void {
    expect(sceneLessonCheck($break)['problems'])->toContain($problem);
})->with([
    'scene against the slide' => [fn (array &$l) => $l['slides'][2]['scene']['a'] = 7, 'slides.2.scene: no calculation on the slide is 7+6'],
    'other way round' => [fn (array &$l) => $l['slides'][7]['scene']['b'] = 26, 'slides.7.scene: no calculation on the slide is 52−26'],
    'part of a longer number' => [function (array &$l): void {
        $l['slides'][4]['lines'][1] = '`136 + 47 = 183`';
    }, 'slides.4.scene: no calculation on the slide is 36+47'],
    'line that ends elsewhere' => [fn (array &$l) => $l['slides'][8]['scene']['jumps'] = [30, -2], 'slides.8.scene: no calculation on the slide is 47+30−2'],
    'build without alt' => [function (array &$l): void {
        unset($l['slides'][2]['alt']);
    }, 'slides.2.alt: is missing'],
    'build without its reason' => [function (array &$l): void {
        unset($l['slides'][2]['why']);
    }, 'slides.2.why: is missing'],
    'stop outside explain' => [fn (array &$l) => $l['slides'][6]['scene']['at'] = 1, 'slides.6.scene.at: is allowed only on an explain slide'],
    'falling stops' => [function (array &$l): void {
        $l['slides'][5]['steps'][1]['at'] = 0;
    }, 'slides.5.steps.1.at: must not fall, 1 stands before it'],
    'more jumps than the line has' => [fn (array &$l) => $l['slides'][12]['steps'][0]['at'] = 6, 'slides.12.steps.0.at: the scene has only 5 jumps'],
    'stops without a live scene' => [function (array &$l): void {
        unset($l['slides'][12]['scene'], $l['slides'][12]['alt']);
        $l['slides'][12]['steps'][0]['at'] = 1;
    }, 'slides.12.steps.0.at: needs a scene of jumps, '.implode(', ', LessonScenes::LIVE)],
    'live scene that never moves' => [function (array &$l): void {
        unset($l['slides'][5]['steps'][0]['at'], $l['slides'][5]['steps'][1]['at']);
    }, 'slides.5.steps: at least one step must hold at, or the scene never moves'],
    'odd number of cards' => [function (array &$l): void {
        array_pop($l['slides'][1]['items']);
    }, 'slides.1.items: must hold 4, 6 or 8 cards, has 5'],
    'wrong card' => [fn (array &$l) => $l['slides'][1]['items'][2]['answer'] = '8', "slides.1.items.2.answer: '8' does not make '3 + ? = 10' true"],
    'card that answers another' => [fn (array &$l) => $l['slides'][1]['items'][2]['answer'] = '9 + 1 = 10', "slides.1.items.2.answer: '9 + 1 = 10' does not make '3 + ? = 10' true"],
    'card in words' => [fn (array &$l) => $l['slides'][1]['items'][2]['answer'] = 'yetti', "slides.1.items.2.answer: 'yetti' does not make '3 + ? = 10' true"],
]);

it('accepts a lesson with the tools for sharing, measuring, weighing, time and places', function (): void {
    expect(app(LessonValidator::class)->validate(SceneLesson::tools())['problems'])->toBe([]);
});

it('refuses a lesson whose slides do not fit these tools', function (Closure $break, string $problem): void {
    expect(app(LessonValidator::class)->validate(SceneLesson::tools($break))['problems'])->toContain($problem);
})->with([
    'another sharing' => [fn (array &$l) => $l['slides'][2]['scene']['plates'] = 4, 'slides.2.scene: no calculation on the slide is 36:4'],
    'another length' => [fn (array &$l) => $l['slides'][4]['scene']['from'] = 3, 'slides.4.scene: no calculation on the slide is 8−3'],
    'another weight' => [fn (array &$l) => $l['slides'][6]['scene']['right'] = [4, 5], 'slides.6.scene: no calculation on the slide is 6 + 3 = 4 + 5'],
    'part of an equation' => [fn (array &$l) => $l['slides'][6]['why'] = '`6 + 3 = 5 + 4 + 0`', 'slides.6.scene: no calculation on the slide is 6 + 3 = 5 + 4'],
    'another sign' => [fn (array &$l) => $l['slides'][7]['scene']['right'] = [9], 'slides.7.scene: no calculation on the slide is 7 + 2 = 9'],
    'another amount' => [fn (array &$l) => $l['slides'][10]['scene']['small'] = 700, 'slides.10.scene: no calculation on the slide is 6 km 700 m = 6700 m'],
]);

it('reads the amount of a place table with its units and without them', function (string $calculation, bool $agrees): void {
    $slide = ['kind' => 'build', 'scene' => ['type' => 'places', 'big' => 3, 'small' => 50, 'units' => 'kg g']];

    expect(app(LessonScenes::class)->problems($slide, [$calculation], 'scene') === [])->toBe($agrees);
})->with([
    ['3 kg 50 g = 3050 g', true],
    ['3 kg 50 g = ? g', true],
    ['3050 g = 3 kg 50 g', true],
    ['3000 + 50 = 3050', true],
    ['3 kg 500 g = 3500 g', false],
    ['3 km 50 m = 3050 m', false],
    ['3 kg = 3000 g', false],
    ['13050 − 50 = 13000', false],
]);

it('does not take the end of a pencil from 0 for the answer of another calculation', function (): void {
    $slide = ['kind' => 'explain', 'scene' => ['type' => 'ruler', 'from' => 0, 'to' => 5, 'max' => 8, 'way' => 'count']];
    $scenes = app(LessonScenes::class);

    expect($scenes->problems($slide, ['5 − 1 = 4'], 'scene'))->toBe(['scene: no calculation on the slide is 5−0'])
        ->and($scenes->problems($slide, ['5 − 0 = 5'], 'scene'))->toBe([]);
});

it('compares no clock with the slide', function (): void {
    $slide = ['kind' => 'steps', 'scene' => ['type' => 'clock', 'from' => '10:15']];

    expect(app(LessonScenes::class)->problems($slide, ['5 · 3 = 15'], 'scene'))->toBe([]);
});

it('accepts a card that answers with the whole calculation', function (): void {
    expect(sceneLessonCheck(fn (array &$l) => $l['slides'][1]['items'][2]['answer'] = '3 + 7 = 10')['problems'])->toBe([]);
});

it('reads a card answer as one number, also when it is a sum', function (string $text, bool $right): void {
    $problems = sceneLessonCheck(fn (array &$l) => $l['slides'][1]['items'][2] = ['text' => $text, 'answer' => '4 + 2'])['problems'];

    expect($problems === [])->toBe($right);
})->with([['`12 − ? = 6`', true], ['`12 − ? = 10`', false]]);

it('lists cards that hold no calculation for a person', function (): void {
    $found = sceneLessonCheck(fn (array &$l) => $l['slides'][1]['items'] = [
        ['text' => 'uchburchak', 'answer' => '3 ta tomon'], ['text' => 'kvadrat', 'answer' => '4 ta tomon'],
        ['text' => '`3 + ? = 10`', 'answer' => '7'], ['text' => 'beshburchak', 'answer' => '5 ta tomon'],
    ]);

    expect($found['problems'])->toBe([])
        ->and($found['unchecked'])->toBe(['cards: kartalar: uchburchak – 3 ta tomon; kvadrat – 4 ta tomon; `3 + ? = 10` – 7; beshburchak – 5 ta tomon']);
});

it('writes what a scene shows as a calculation', function (array $scene, string $answer): void {
    expect(app(LessonScenes::class)->answer($scene))->toBe($answer);
})->with([
    [['type' => 'frame', 'a' => 8, 'b' => 6, 'sign' => '+'], '8 + 6 = 14'],
    [['type' => 'blocks', 'a' => 204], '204'],
    [['type' => 'blocks', 'a' => 52, 'b' => 27, 'sign' => '−'], '52 − 27 = 25'],
    [['type' => 'line', 'min' => 0, 'max' => 100, 'tick' => 1, 'label' => 10, 'from' => 47, 'jumps' => [30, -1], 'unit' => 'sm'], '47 + 30 − 1 = 76 sm'],
    [['type' => 'bar', 'model' => 'parts', 'known' => [7, 5], 'whole' => 20, 'ask' => 'part', 'names' => ['A', 'B', 'D']], '20 − 7 − 5 = 8'],
    [['type' => 'bar', 'model' => 'more', 'a' => 18, 'by' => 7, 'ask' => 'both', 'names' => ['A', 'B']], '18 + 18 + 7 = 43'],
    [['type' => 'bar', 'model' => 'more', 'a' => 12, 'b' => 20, 'ask' => 'by', 'names' => ['A', 'B']], '20 − 12 = 8'],
    [['type' => 'bar', 'model' => 'times', 'one' => 6, 'times' => 4, 'ask' => 'both', 'names' => ['A', 'B']], '6 · 4 + 6 = 30'],
    [['type' => 'share', 'total' => 36, 'plates' => 6, 'item' => 'walnut'], '36 : 6 = 6'],
    [['type' => 'ruler', 'from' => 2, 'to' => 8, 'max' => 9, 'way' => 'zero'], '8 − 2 = 6'],
    [['type' => 'scale', 'left' => ['x', 1], 'right' => [5, 4]], '8 + 1 = 5 + 4'],
    [['type' => 'scale', 'left' => [4], 'right' => [5, 4]], '4 < 5 + 4'],
    [['type' => 'clock', 'from' => '11:40', 'to' => '12:15'], '11:40 → 12:15'],
    [['type' => 'places', 'big' => 3, 'small' => 50, 'units' => 'kg g'], '3 kg 50 g = 3050 g'],
    [['type' => 'places', 'big' => 3, 'small' => 0, 'units' => 'km m'], '3 km = 3000 m'],
    [['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 9, 'k' => 2, 'more' => 5]], 'ask' => 'add'], '2/9 + 5/9 = 7/9'],
    [['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 9, 'k' => 8, 'less' => 3]], 'ask' => 'take'], '8/9 − 3/9 = 5/9'],
    [['type' => 'parts', 'shape' => 'circle', 'rows' => [['n' => 4, 'k' => 1], ['n' => 7, 'k' => 1]], 'ask' => 'compare'], '1/4 > 1/7'],
    [['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 5, 'k' => 3]], 'ask' => 'shade', 'of' => 20], '20 : 5 · 3 = 12'],
    [['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 5, 'k' => 3], ['n' => 4, 'k' => 1]], 'ask' => 'shade'], '3/5, 1/4'],
    [['type' => 'hundred', 'a' => '0,8', 'b' => '0,35'], '0,8 > 0,35'],
    [['type' => 'hundred', 'a' => '0,08', 'b' => '0,1'], '0,08 < 0,1'],
    [['type' => 'grid', 'w' => 8, 'h' => 3, 'show' => 'area', 'unit' => 'dm'], '8 · 3 = 24 dm²'],
    [['type' => 'grid', 'w' => 8, 'h' => 3, 'show' => 'around', 'unit' => 'dm'], '(8 + 3) · 2 = 22 dm'],
    [['type' => 'division', 'a' => 619, 'b' => 6], '619 : 6 = 103 (qold. 1)'],
    [['type' => 'division', 'a' => 812, 'b' => 4], '812 : 4 = 203'],
    [['type' => 'round', 'n' => 268, 'to' => 100], '268 ≈ 300'],
    [['type' => 'round', 'n' => 243, 'to' => 10], '243 ≈ 240'],
    [['type' => 'round', 'n' => 36500, 'to' => 1000], '36500 ≈ 37000'],
]);

it('sends no closed build slide, card or scene to a person without access', function (): void {
    $page = html_entity_decode(sceneLessonPage(false), ENT_QUOTES);

    expect(substr_count($page, 'data-slide="'))->toBe(5)
        ->and(substr_count($page, 'data-live="'))->toBe(2)
        ->and(substr_count($page, 'data-card="'))->toBe(6)
        ->and($page)->not->toContain('"type":"blocks"')->not->toContain("O'nlikni ochamiz")->not->toContain('Umida')->not->toContain('lesson-plan"');
});

it('prints the task, the answer and the reason of build slides and both sides of cards', function (): void {
    $page = sceneLessonPage(true);
    $plan = (string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) strstr($page, '<article class="lesson-plan">')), ENT_QUOTES));

    expect($plan)->toContain('8 ta shar bor edi, yana 6 ta keldi. 8 + 6 = ?')
        ->toContain('Javob: 8 + 6 = 14. 8 + 2 + 4 = 14')
        ->toContain('Javob: 47 + 30 − 1 = 76 sm. 47 + 30 − 1 = 76')
        ->toContain('Javob: 18 + 18 + 7 = 43. 18 + 25 = 43')
        ->toContain('6 + ? = 10 → 4')
        ->toContain('4 + 7 = ? → 11')
        ->and(substr_count($page, 'data-live="'))->toBe(substr_count($page, '<p class="ls-alt">') - 1);
});

it('gives the texts of the scenes to the script in the language of the page', function (): void {
    expect(html_entity_decode(sceneLessonPage(true), ENT_QUOTES))->toContain(json_encode(__('lessons.present.scene.again', locale: 'uz')));
});

it('makes the lesson gate refuse what the importer refuses', function (): void {
    $lesson = SceneLesson::document();
    $last = array_key_last($lesson['slides']);
    $lesson['slides'][$last]['homework'] = [str_repeat('a', 29)];
    $file = tempnam(sys_get_temp_dir(), 'lesson');
    file_put_contents($file, json_encode($lesson, JSON_THROW_ON_ERROR));
    $run = new Process(['node', base_path('scripts/check-lesson.mjs'), $file], base_path(), ['PHP_BINARY' => PHP_BINARY]);
    $run->run();
    unlink($file);

    expect($run->getExitCode())->toBe(1)
        ->and($run->getOutput())->toContain("importer: slides.{$last}.homework.0: must be 3 to 28 characters, has 29");
});

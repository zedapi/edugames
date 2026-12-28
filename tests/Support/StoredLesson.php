<?php

namespace Tests\Support;

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

final class StoredLesson
{
    public static function create(string $slug = 'sinov-darsi', array $values = [], int $grade = 3): Lesson
    {
        $document = InventedLesson::document();

        return Lesson::query()->create([
            'source' => 'lesson-'.$slug,
            'slug' => $slug,
            'language' => 'uz',
            'subject_id' => self::subject()->getKey(),
            'grade_id' => EducationGrade::query()->where('number', $grade)->sole()->getKey(),
            'quarter' => 1,
            'title' => $document['title'],
            'summary' => $document['summary'],
            'minutes' => $document['minutes'],
            'slides_count' => count($document['slides']),
            'document' => $document,
            'content_hash' => hash('sha256', $slug),
            ...$values,
        ]);
    }

    public static function published(string $slug): Lesson
    {
        return self::create($slug, ['status' => Lesson::STATUS_PUBLISHED, 'published_at' => now()]);
    }

    public static function subject(): EducationSubject
    {
        return EducationSubject::query()->updateOrCreate(['slug' => 'matematika'], ['code' => 'matematika', 'name' => 'Matematika']);
    }

    public static function files(): string
    {
        $root = sys_get_temp_dir().'/stored-lesson-'.bin2hex(random_bytes(6));
        File::makeDirectory($root.'/public/images/lessons', 0755, true);
        File::makeDirectory($root.'/maths/topics', 0755, true);
        app()->usePublicPath($root.'/public');

        foreach (InventedLesson::PICTURES as $picture) {
            File::put($root.'/public/images/lessons/'.$picture, 'x');
        }

        File::put($root.'/maths/index.json', json_encode(['published' => true, 'topics' => [InventedLesson::ARTICLE]]));
        File::put($root.'/maths/topics/'.InventedLesson::ARTICLE.'.json', json_encode(['slug' => InventedLesson::ARTICLE]));
        config()->set('edugames.maths.content_path', $root.'/maths');

        return $root;
    }

    public static function game(array $values = []): ContentSet
    {
        $ownerId = (int) config('edugames.official_sets.owner_id');
        $owner = User::query()->find($ownerId) ?? User::factory()->create(['id' => $ownerId]);

        return ContentSet::query()->create([
            'public_id' => (string) Str::ulid(),
            'uuid' => (string) Str::uuid(),
            'owner_id' => $owner->getKey(),
            'subject_id' => self::subject()->getKey(),
            'type' => 'game_questions',
            'title' => 'Sinov',
            'language' => 'uz',
            'visibility' => 'public',
            'status' => 'published',
            'items_count' => 10,
            'config' => [
                'game_key' => 'tug_of_war',
                'official_source' => InventedLesson::GAME,
                'grade_ids' => [EducationGrade::query()->where('number', 3)->sole()->getKey()],
            ],
            ...$values,
        ]);
    }
}

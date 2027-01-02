<?php

declare(strict_types=1);

use App\Models\Lesson;
use App\Models\User;
use App\Services\Lessons\LessonAccess;
use App\Services\Lessons\LessonCatalog;
use App\Services\Lessons\LessonValidator;
use App\Services\Maths\MathsGameButton;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

$file = $argv[1] ?? '';
$document = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

if (! is_array($document) || ! is_array($document['slides'] ?? null)) {
    fwrite(STDERR, "render-lesson: {$file} is not a lesson file\n");

    exit(1);
}

$environment = [
    'APP_ENV' => 'testing',
    'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'APP_URL' => 'https://lesson-check.test',
    'APP_CONFIG_CACHE' => sys_get_temp_dir().'/no-lesson-config.php',
    'APP_ROUTES_CACHE' => sys_get_temp_dir().'/no-lesson-routes.php',
    'ASSET_URL' => '',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:',
    'CACHE_STORE' => 'array',
    'CACHE_LIMITER_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'LOG_CHANNEL' => 'stderr',
    'ANALYTICS_ENABLED' => 'false',
    'LESSONS_ENABLED' => 'true',
];

foreach ($environment as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

require dirname(__DIR__).'/vendor/autoload.php';

$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    fwrite(STDERR, "render-lesson: refuses to run against a real database\n");

    exit(1);
}

config()->set('app.debug', false);
config()->set('edugames.analytics.enabled', false);

$problems = $app->make(LessonValidator::class)->validate($document, host: false)['problems'];

if ($problems !== []) {
    echo json_encode(['slides' => array_column($document['slides'], 'id'), 'problems' => $problems], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    exit(0);
}

$lesson = (new Lesson)->forceFill([
    ...array_intersect_key($document, array_flip(['source', 'slug', 'language', 'quarter', 'counterpart', 'title', 'summary', 'minutes'])),
    'slides_count' => count($document['slides']),
    'status' => Lesson::STATUS_PUBLISHED,
    'document' => $document,
]);

$app->instance(LessonCatalog::class, new class($lesson) extends LessonCatalog
{
    public function __construct(private readonly Lesson $lesson) {}

    public function find(string $language, string $slug, ?User $user): ?Lesson
    {
        return $this->lesson;
    }
});

$app->instance(MathsGameButton::class, new class extends MathsGameButton
{
    public function __construct() {}

    public function resolve(array $game, int $grade, string $language = 'uz'): array
    {
        return ['url' => 'https://lesson-check.test/game', 'label' => (string) ($game['label'] ?? '')];
    }
});

$render = function (bool $full) use ($app, $document): string {
    $app->instance(LessonAccess::class, new class($full) extends LessonAccess
    {
        public function __construct(private readonly bool $full) {}

        public function hasFull(?User $user): bool
        {
            return $this->full;
        }
    });

    $response = $app->make(Kernel::class)->handle(Request::create("https://lesson-check.test/{$document['language']}/lessons/{$document['slug']}/present"));

    if ($response->getStatusCode() !== 200) {
        fwrite(STDERR, 'render-lesson: the page answered '.$response->getStatusCode()."\n".($response->exception ?? '')."\n");

        exit(1);
    }

    return (string) $response->getContent();
};

echo json_encode([
    'slides' => array_column($document['slides'], 'id'),
    'language' => $document['language'],
    'open' => (new LessonAccess)->openSlides(),
    'full' => $render(true),
    'cut' => $render(false),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

<?php

declare(strict_types=1);

const COMMENT_AUDIT_VERSION = '1.0.0';

if (PHP_OS_FAMILY === 'Windows' && function_exists('sapi_windows_cp_set')) {
    sapi_windows_cp_set(65001);
}

$projectRoot = dirname(__DIR__);
$options = parseOptions(array_slice($argv, 1));
$files = discoverFiles($projectRoot, $options['paths']);
$findings = [];

foreach ($files as $file) {
    $absolutePath = $projectRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file);
    $content = file_get_contents($absolutePath);

    if ($content === false || str_contains($content, "\0")) {
        continue;
    }

    foreach (mergeAdjacentLineComments(extractComments($file, $content)) as $comment) {
        $classification = classifyComment($file, $comment['text']);
        $findings[] = [
            'path' => $file,
            'line_start' => $comment['line_start'],
            'line_end' => $comment['line_end'],
            'syntax' => $comment['syntax'],
            'status' => $classification['status'],
            'confidence' => $classification['confidence'],
            'reason' => $classification['reason'],
            'excerpt' => excerpt($comment['text']),
        ];
    }
}

$findings = deduplicateFindings($findings);
usort($findings, static fn (array $left, array $right): int => [
    $left['path'],
    $left['line_start'],
    $left['line_end'],
] <=> [
    $right['path'],
    $right['line_start'],
    $right['line_end'],
]);

$candidates = array_values(array_filter(
    $findings,
    static fn (array $finding): bool => $finding['status'] === 'review',
));

$summary = buildSummary($files, $findings, $candidates);

if ($options['format'] === 'json') {
    echo json_encode([
        'version' => COMMENT_AUDIT_VERSION,
        'mode' => 'dry-run',
        'summary' => $summary,
        'findings' => $options['showProtected'] ? $findings : $candidates,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE).PHP_EOL;
} else {
    renderTextReport($summary, $options['showProtected'] ? $findings : $candidates, $options['max']);
}

exit($options['failOnCandidates'] && $candidates !== [] ? 2 : 0);

function parseOptions(array $arguments): array
{
    $options = [
        'format' => 'text',
        'max' => 200,
        'paths' => [],
        'showProtected' => false,
        'failOnCandidates' => false,
    ];

    foreach ($arguments as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            echo <<<'HELP'
Comment audit (dry-run only)

Usage:
  php scripts/comment-audit.php [options]

Options:
  --format=text|json       Report format (default: text)
  --max=N                  Maximum text findings to print (default: 200)
  --paths=app,resources    Limit the scan to project-relative paths
  --show-protected         Include protected comments in the report
  --fail-on-candidates     Exit with code 2 when review candidates exist
  --help                   Show this help

The script never edits source files. AI authorship cannot be proven from text;
confidence values are review priorities, not deletion decisions.
HELP;
            echo PHP_EOL;
            exit(0);
        }

        if (preg_match('/^--format=(text|json)$/', $argument, $matches) === 1) {
            $options['format'] = $matches[1];

            continue;
        }

        if (preg_match('/^--max=(\d+)$/', $argument, $matches) === 1) {
            $options['max'] = max(0, (int) $matches[1]);

            continue;
        }

        if (str_starts_with($argument, '--paths=')) {
            $paths = array_filter(array_map('trim', explode(',', substr($argument, 8))));
            $options['paths'] = array_values(array_map(
                static fn (string $path): string => trim(str_replace('\\', '/', $path), '/'),
                $paths,
            ));

            continue;
        }

        if ($argument === '--show-protected') {
            $options['showProtected'] = true;

            continue;
        }

        if ($argument === '--fail-on-candidates') {
            $options['failOnCandidates'] = true;

            continue;
        }

        fwrite(STDERR, "Unknown option: {$argument}".PHP_EOL);
        exit(64);
    }

    return $options;
}

function discoverFiles(string $projectRoot, array $requestedPaths): array
{
    $defaultPaths = [
        'app',
        'bootstrap',
        'config',
        'database',
        'lang',
        'public',
        'realtime',
        'resources',
        'routes',
        'scripts',
        'tests',
        'artisan',
        'vite.config.js',
    ];
    $paths = $requestedPaths === [] ? $defaultPaths : $requestedPaths;
    $files = [];

    foreach ($paths as $relativePath) {
        if ($relativePath === '' || str_contains($relativePath, '..')) {
            fwrite(STDERR, "Unsafe path rejected: {$relativePath}".PHP_EOL);
            exit(64);
        }

        $absolutePath = $projectRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

        if (is_file($absolutePath)) {
            if (isSupportedFile($relativePath) && ! isExcludedPath($relativePath)) {
                $files[] = str_replace('\\', '/', $relativePath);
            }

            continue;
        }

        if (! is_dir($absolutePath)) {
            fwrite(STDERR, "Path not found: {$relativePath}".PHP_EOL);
            exit(66);
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($absolutePath, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $item) {
            if (! $item->isFile() || $item->isLink()) {
                continue;
            }

            $path = str_replace('\\', '/', substr($item->getPathname(), strlen($projectRoot) + 1));

            if (isSupportedFile($path) && ! isExcludedPath($path)) {
                $files[] = $path;
            }
        }
    }

    $files = array_values(array_unique($files));
    sort($files);

    return $files;
}

function isSupportedFile(string $path): bool
{
    $lowerPath = strtolower($path);

    if (str_ends_with($lowerPath, '.blade.php')) {
        return true;
    }

    return in_array(pathinfo($lowerPath, PATHINFO_EXTENSION), [
        'php', 'js', 'cjs', 'mjs', 'ts', 'tsx', 'jsx', 'vue', 'css', 'scss', 'sass', 'less',
    ], true);
}

function isExcludedPath(string $path): bool
{
    $path = '/'.strtolower(str_replace('\\', '/', $path)).'/';
    $excluded = [
        '/vendor/',
        '/node_modules/',
        '/storage/',
        '/bootstrap/cache/',
        '/public/build/',
        '/public/assets/',
        '/public/css/filament/',
        '/public/js/filament/',
        '/public/hot/',
        '/coverage/',
        '/.git/',
    ];

    foreach ($excluded as $fragment) {
        if (str_contains($path, $fragment)) {
            return true;
        }
    }

    return str_ends_with($path, '/scripts/comment-audit.php/');
}

function extractComments(string $path, string $content): array
{
    $comments = [];
    $lowerPath = strtolower($path);

    if (str_ends_with($lowerPath, '.php')) {
        $comments = array_merge($comments, extractPhpComments($content));
    }

    if (str_ends_with($lowerPath, '.blade.php')) {
        $comments = array_merge($comments, extractDelimitedComments($content, '/{{--.*?--}}/s', 'blade'));
        $comments = array_merge($comments, extractDelimitedComments($content, '/<!--.*?-->/s', 'html'));
        $comments = array_merge($comments, extractCStyleComments($content));
    } elseif (! str_ends_with($lowerPath, '.php')) {
        $comments = array_merge($comments, extractCStyleComments($content));
        $comments = array_merge($comments, extractDelimitedComments($content, '/<!--.*?-->/s', 'html'));
    }

    return $comments;
}

function mergeAdjacentLineComments(array $comments): array
{
    usort($comments, static fn (array $left, array $right): int => [
        $left['line_start'],
        $left['line_end'],
    ] <=> [
        $right['line_start'],
        $right['line_end'],
    ]);

    $merged = [];

    foreach ($comments as $comment) {
        $lastIndex = array_key_last($merged);

        if ($lastIndex !== null
            && in_array($comment['syntax'], ['php', 'line'], true)
            && $merged[$lastIndex]['syntax'] === $comment['syntax']
            && $comment['line_start'] === $merged[$lastIndex]['line_end'] + 1
            && isLineComment($comment['text'])
            && isLineComment($merged[$lastIndex]['text'])) {
            $merged[$lastIndex]['text'] .= "\n".$comment['text'];
            $merged[$lastIndex]['line_end'] = $comment['line_end'];

            continue;
        }

        $merged[] = $comment;
    }

    return $merged;
}

function isLineComment(string $comment): bool
{
    return preg_match('/^\s*(?:\/\/|#)/', $comment) === 1;
}

function extractPhpComments(string $content): array
{
    $comments = [];

    try {
        $tokens = token_get_all($content, TOKEN_PARSE);
    } catch (ParseError) {
        $tokens = token_get_all($content);
    }

    foreach ($tokens as $token) {
        if (! is_array($token) || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        $lineStart = $token[2];
        $comments[] = [
            'text' => $token[1],
            'line_start' => $lineStart,
            'line_end' => $lineStart + substr_count($token[1], "\n"),
            'syntax' => $token[0] === T_DOC_COMMENT ? 'phpdoc' : 'php',
        ];
    }

    return $comments;
}

function extractDelimitedComments(string $content, string $pattern, string $syntax): array
{
    $comments = [];
    preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE);

    foreach ($matches[0] as [$text, $offset]) {
        $lineStart = lineNumberAt($content, $offset);
        $comments[] = [
            'text' => $text,
            'line_start' => $lineStart,
            'line_end' => $lineStart + substr_count($text, "\n"),
            'syntax' => $syntax,
        ];
    }

    return $comments;
}

function extractCStyleComments(string $content): array
{
    $comments = [];
    $length = strlen($content);
    $index = 0;
    $quote = null;
    $escaped = false;

    while ($index < $length) {
        $character = $content[$index];
        $next = $index + 1 < $length ? $content[$index + 1] : '';

        if ($quote !== null) {
            if ($escaped) {
                $escaped = false;
            } elseif ($character === '\\') {
                $escaped = true;
            } elseif ($character === $quote) {
                $quote = null;
            }
            $index++;

            continue;
        }

        if (in_array($character, ["'", '"', '`'], true)) {
            $quote = $character;
            $index++;

            continue;
        }

        if ($character === '/' && $next === '/') {
            $start = $index;
            $end = strpos($content, "\n", $index + 2);
            $end = $end === false ? $length : $end;
            $text = substr($content, $start, $end - $start);
            $lineStart = lineNumberAt($content, $start);
            $comments[] = [
                'text' => $text,
                'line_start' => $lineStart,
                'line_end' => $lineStart,
                'syntax' => 'line',
            ];
            $index = $end;

            continue;
        }

        if ($character === '/' && $next === '*') {
            $start = $index;
            $closing = strpos($content, '*/', $index + 2);
            $end = $closing === false ? $length : $closing + 2;
            $text = substr($content, $start, $end - $start);
            $lineStart = lineNumberAt($content, $start);
            $comments[] = [
                'text' => $text,
                'line_start' => $lineStart,
                'line_end' => $lineStart + substr_count($text, "\n"),
                'syntax' => str_starts_with($text, '/**') ? 'docblock' : 'block',
            ];
            $index = $end;

            continue;
        }

        $index++;
    }

    return $comments;
}

function lineNumberAt(string $content, int $offset): int
{
    return substr_count(substr($content, 0, $offset), "\n") + 1;
}

function classifyComment(string $path, string $comment): array
{
    $normalized = normalizeComment($comment);
    $lower = strtolower($normalized);

    if ($normalized === '' || preg_match('/^[.\-=_*|\s]+$/u', $normalized) === 1) {
        return protectedComment('empty or separator');
    }

    if (preg_match('/\b(SPDX-License-Identifier|copyright|@license|permission is hereby granted)\b/i', $comment) === 1) {
        return protectedComment('license or copyright');
    }

    if (preg_match('/\bgenerated by\b.*https?:\/\//i', $normalized) === 1) {
        return protectedComment('generator attribution');
    }

    if (preg_match('/(@(?:var|param|return|throws|template|property|method|mixin|extends|implements|deprecated|see|link|inheritdoc|phpstan|psalm|vite-ignore|ts-ignore|ts-expect-error)|eslint-|stylelint-|prettier-|phpcs:|noinspection|istanbul ignore|c8 ignore|NOSONAR|sourceMappingURL|webpack)/i', $comment) === 1) {
        return protectedComment('type contract or tool directive');
    }

    if (isLaravelBanner($comment)) {
        return protectedComment('Laravel-style configuration banner');
    }

    if (isKnownLaravelScaffoldComment($normalized)) {
        return protectedComment('known Laravel scaffold text');
    }

    if (preg_match('/\b(generated by|AI[- ]generated|as an AI|ChatGPT|Claude|Copilot|language model)\b/i', $normalized) === 1) {
        return reviewComment('high', 'explicit AI or generator marker');
    }

    if (preg_match('/\b(?:Task\s*(?:#?\d+)|Round\s*\d+|QA pass(?:\s+v?\d+)?|final (?:fix|live|online|browser|host|UI|QA|polish))\b/i', $normalized) === 1) {
        return reviewComment('high', 'implementation-task or iteration metadata');
    }

    if (looksLikeCommentedOutCode($normalized)) {
        return reviewComment('high', 'commented-out code');
    }

    if (preg_match('/^(first|second|third|next|finally|step\s*\d+|note|important|remember|we need to|we should|here we|this (method|function|class|code)|make sure|ensure that)\b[:,-]?/i', $normalized) === 1) {
        return reviewComment('high', 'tutorial or assistant-style phrasing');
    }

    if (preg_match('/\b(TODO|FIXME|HACK|XXX)\b/i', $normalized) === 1) {
        return reviewComment('medium', 'maintenance marker requires human review');
    }

    $wordCount = preg_match_all('/[\p{L}\p{N}_]+/u', $normalized);

    if ($wordCount >= 9 || str_contains($normalized, "\n")) {
        return reviewComment('medium', 'explanatory prose; authorship is unknown');
    }

    if (preg_match('/^[A-Z][\p{L}\p{N} _\/-]{2,50}$/u', $normalized) === 1) {
        return reviewComment('low', 'section label');
    }

    return reviewComment('low', 'short comment; authorship is unknown');
}

function normalizeComment(string $comment): string
{
    $lines = preg_split('/\R/u', $comment) ?: [];
    $lines = array_map(
        static function (string $line): string {
            $line = preg_replace('/(?:\*\/|-->|--}})\s*$/u', '', $line) ?? $line;
            $line = preg_replace('/^\s*(?:\/\/|#|\/\*+|<!--|{{--|\*)\s?/u', '', $line) ?? $line;

            return trim($line);
        },
        $lines,
    );

    return trim((string) preg_replace('/\s+/u', ' ', implode(' ', $lines)));
}

function isLaravelBanner(string $comment): bool
{
    return preg_match('/\|\s*[A-Z][^\r\n|]+\s*\|/u', $comment) === 1
        && substr_count($comment, '|') >= 3
        && preg_match('/[-]{20,}/', $comment) === 1;
}

function isKnownLaravelScaffoldComment(string $comment): bool
{
    $knownTexts = [
        'Create a new component instance.',
        'Get the view / contents that represent the component.',
        'Get the validation rules that apply to the request.',
        'Handle an incoming request.',
        'Register any application services.',
        'Bootstrap any application services.',
        'Run the database seeds.',
        'Reverse the migrations.',
        'Run the migrations.',
        'A basic feature test example.',
        'A basic unit test example.',
    ];

    foreach ($knownTexts as $knownText) {
        if (str_contains($comment, $knownText)) {
            return true;
        }
    }

    return false;
}

function looksLikeCommentedOutCode(string $comment): bool
{
    if (preg_match('/^(?:public|protected|private)\s+(?:(?:static|readonly)\s+)*(?:function|const|class|\$)/i', $comment) === 1) {
        return true;
    }

    if (preg_match('/^(?:static|final|abstract|function|class|interface|trait|enum|if\s*\(|else\s*[{:]|elseif\s*\(|foreach\s*\(|for\s*\(|while\s*\(|switch\s*\(|case\s+|throw\s+|try\s*{|catch\s*\(|namespace\s+|require(?:_once)?\s*\(?|include(?:_once)?\s*\(?|const\s+|let\s+|var\s+|import\s+.+\s+from\s+|export\s+(?:default|const|function|class))\b/i', $comment) === 1) {
        return true;
    }

    if (preg_match('/^use\s+[A-Z_a-z\\\\]+(?:\s+as\s+\w+)?;$/', $comment) === 1) {
        return true;
    }

    if (preg_match('/^return\s+(?:\$|["\'\[]|\d|true\b|false\b|null\b|new\s+|[A-Za-z_$][\w$]*(?:\.|->|::|\())/i', $comment) === 1) {
        return true;
    }

    return preg_match('/^(?:\$[A-Za-z_]|[A-Za-z_$][\w$]*(?:\.|->|::)[\w$]+\s*\(|[}\]{);]+$)/', $comment) === 1;
}

function protectedComment(string $reason): array
{
    return ['status' => 'protected', 'confidence' => 'n/a', 'reason' => $reason];
}

function reviewComment(string $confidence, string $reason): array
{
    return ['status' => 'review', 'confidence' => $confidence, 'reason' => $reason];
}

function excerpt(string $comment): string
{
    $excerpt = normalizeComment($comment);

    if (function_exists('mb_strlen') && mb_strlen($excerpt) > 140) {
        return mb_substr($excerpt, 0, 137).'...';
    }

    return strlen($excerpt) > 140 ? substr($excerpt, 0, 137).'...' : $excerpt;
}

function deduplicateFindings(array $findings): array
{
    $unique = [];

    foreach ($findings as $finding) {
        $key = implode('|', [
            $finding['path'],
            $finding['line_start'],
            $finding['line_end'],
            $finding['excerpt'],
        ]);
        $unique[$key] ??= $finding;
    }

    return array_values($unique);
}

function buildSummary(array $files, array $findings, array $candidates): array
{
    $confidence = ['high' => 0, 'medium' => 0, 'low' => 0];

    foreach ($candidates as $candidate) {
        $confidence[$candidate['confidence']]++;
    }

    return [
        'files_scanned' => count($files),
        'comments_found' => count($findings),
        'protected_comments' => count($findings) - count($candidates),
        'review_candidates' => count($candidates),
        'by_confidence' => $confidence,
    ];
}

function renderTextReport(array $summary, array $findings, int $max): void
{
    echo 'Comment audit '.COMMENT_AUDIT_VERSION.' (dry-run; no files changed)'.PHP_EOL;
    echo "Files scanned:       {$summary['files_scanned']}".PHP_EOL;
    echo "Comments found:      {$summary['comments_found']}".PHP_EOL;
    echo "Protected comments:  {$summary['protected_comments']}".PHP_EOL;
    echo "Review candidates:   {$summary['review_candidates']}".PHP_EOL;
    echo "  high:               {$summary['by_confidence']['high']}".PHP_EOL;
    echo "  medium:             {$summary['by_confidence']['medium']}".PHP_EOL;
    echo "  low:                {$summary['by_confidence']['low']}".PHP_EOL;
    echo PHP_EOL;

    $shown = 0;

    foreach ($findings as $finding) {
        if ($shown >= $max) {
            break;
        }

        $range = $finding['line_start'] === $finding['line_end']
            ? (string) $finding['line_start']
            : "{$finding['line_start']}-{$finding['line_end']}";
        $label = $finding['status'] === 'protected' ? 'protected' : $finding['confidence'];
        echo "[{$label}] {$finding['path']}:{$range} - {$finding['reason']}".PHP_EOL;
        echo "  {$finding['excerpt']}".PHP_EOL;
        $shown++;
    }

    if (count($findings) > $shown) {
        echo PHP_EOL.(count($findings) - $shown).' more finding(s) hidden; use --max=N or --format=json.'.PHP_EOL;
    }

    echo PHP_EOL.'No source file was modified. Review candidates manually before any deletion.'.PHP_EOL;
}

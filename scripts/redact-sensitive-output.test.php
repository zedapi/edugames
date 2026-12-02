<?php

declare(strict_types=1);

$script = __DIR__.'/redact-sensitive-output.php';

if (! is_file($script)) {
    fwrite(STDERR, "missing scripts/redact-sensitive-output.php\n");
    exit(1);
}

/**
 * @return array{int, string, string}
 */
function runRedactor(string $script, string $input, array $arguments = []): array
{
    $process = proc_open(
        [PHP_BINARY, '-n', $script, ...$arguments],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );

    if (! is_resource($process)) {
        throw new RuntimeException('unable to start redactor');
    }

    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $stdout, (string) $stderr];
}

function assertRedactor(bool $condition, string $case): void
{
    if (! $condition) {
        fwrite(STDERR, "failed: {$case}\n");
        exit(1);
    }
}

function okRedactor(string $case): void
{
    fwrite(STDOUT, "ok: {$case}\n");
}

$firstLine = strtok((string) file_get_contents($script), "\n");
assertRedactor($firstLine === '#!/usr/bin/php -n', 'isolated executable shebang');
okRedactor('isolated executable shebang');

$telegram = '123456789:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghi';
$cases = [
    'telegram path and free text' => [
        "warning GET https://api.telegram.org/bot{$telegram}/sendMessage failed; token {$telegram} at send.php:42 HTTP 400\n",
        "warning GET https://api.telegram.org/bot<redacted>/sendMessage failed; token <redacted> at send.php:42 HTTP 400\n",
    ],
    'plain query fields' => [
        "token=fake-token&access_token=fake-access&api_key=fake-key&password=fake-pass&passwd=fake-passwd&secret=fake-secret&chat_id=-100123&user_id=991 HTTP 403\n",
        "token=<redacted>&access_token=<redacted>&api_key=<redacted>&password=<redacted>&passwd=<redacted>&secret=<redacted>&chat_id=<redacted>&user_id=<redacted> HTTP 403\n",
    ],
    'percent encoded query fields' => [
        "token%3Dfake-token%26chat_id%3D-100123%26user_id%3D991\n",
        "token%3D<redacted>%26chat_id%3D<redacted>%26user_id%3D<redacted>\n",
    ],
    'html encoded query fields' => [
        "api_key=fake-key&amp;password=fake-pass&amp;chat_id=-100123\n",
        "api_key=<redacted>&amp;password=<redacted>&amp;chat_id=<redacted>\n",
    ],
    'json and php assignments' => [
        "{\"token\":\"fake-json\", \"status\":400}\n\$config['password'] => 'fake-php'; file.php:17\n",
        "{\"token\":\"<redacted>\", \"status\":400}\n\$config['password'] => '<redacted>'; file.php:17\n",
    ],
    'oauth, bot and api key fields' => [
        "client_secret=fake-client-secret&bot_token=fake-bot-token apikey=fake-apikey {\"client_secret\":\"fake-json-client\"} HTTP 401\n",
        "client_secret=<redacted>&bot_token=<redacted> apikey=<redacted> {\"client_secret\":\"<redacted>\"} HTTP 401\n",
    ],
    'authorization headers' => [
        "request header 'Authorization: Bearer fake-header-bearer' header \"authorization: Basic ZmFrZTpmYWtl\" HTTP 403\n{\"Authorization\":\"Bearer fake-json-bearer\",\"status\":401}\nupstream said Bearer fake-free-bearer rejected\n",
        "request header 'Authorization: Bearer <redacted>' header \"authorization: Basic <redacted>\" HTTP 403\n{\"Authorization\":\"Bearer <redacted>\",\"status\":401}\nupstream said Bearer <redacted> rejected\n",
    ],
    'unterminated quote ends at the line' => [
        "{\"token\":\"fake-unterminated-value\nnext line status=502 file.php:3\n",
        "{\"token\":\"<redacted>\nnext line status=502 file.php:3\n",
    ],
    'already redacted input is stable' => [
        "token=<redacted>&chat_id=<redacted> {\"password\":\"<redacted>\"} Authorization: Bearer <redacted> bot<redacted>/sendMessage\n",
        "token=<redacted>&chat_id=<redacted> {\"password\":\"<redacted>\"} Authorization: Bearer <redacted> bot<redacted>/sendMessage\n",
    ],
    'telegram token before a redaction marker' => [
        "token-path bot{$telegram}<redacted> HTTP 401\n",
        "token-path bot<redacted><redacted> HTTP 401\n",
    ],
    'quoted redaction marker prefix does not hide a value' => [
        "{\"token\":\"<redacted>fake-quoted-suffix\",\"status\":500}\n",
        "{\"token\":\"<redacted>\",\"status\":500}\n",
    ],
    'quoted authorization value keeps its quote boundary' => [
        "{\"Authorization\":\"Token fake part two\",\"status\":401}\n",
        "{\"Authorization\":\"Token <redacted>\",\"status\":401}\n",
    ],
    'redaction marker prefix does not hide a value' => [
        "token=<redacted>fake-suffix-secret status=500\n",
        "token=<redacted> status=500\n",
    ],
    'prefixed and variant key names' => [
        "refresh_token=fake-r auth_token: fake-a DB_PASSWORD=fake-db X-Api-Key: fake-x {\"api_token\":\"fake-j\"} private_key=fake-p signature=fake-s MY_APP_SECRET=fake-m tokens=5 status=500\n",
        "refresh_token=<redacted> auth_token: <redacted> DB_PASSWORD=<redacted> X-Api-Key: <redacted> {\"api_token\":\"<redacted>\"} private_key=<redacted> signature=<redacted> MY_APP_SECRET=<redacted> tokens=5 status=500\n",
    ],
    'quote inside an unquoted value' => [
        "token=fake\"tail status=500 password=fake'tail2&x=1\n",
        "token=<redacted> status=500 password=<redacted>&x=1\n",
    ],
    'authorization header arrays' => [
        "{\"Authorization\":[\"Bearer fake-arr-1\"]} 'Authorization' => ['Basic fake-arr-2'] {\"token\":[\"fake a b\"]}\n",
        "{\"Authorization\":[\"Bearer <redacted>\"]} 'Authorization' => ['Basic <redacted>'] {\"token\":[\"<redacted>\"]}\n",
    ],
    'authorization schemes outside the single-token list' => [
        "Authorization: Negotiate fake-neg status=1\nAuthorization: Digest username=\"u\", response=\"fake-digest\"\nAuthorization: fake-no-scheme rest\nAuthorization: DPoP fake-dpop x=1\nAuthorization%3A%20Bearer%20fake-pct%26next=1\n",
        "Authorization: Negotiate <redacted> status=1\nAuthorization: Digest <redacted>\nAuthorization: <redacted>\nAuthorization: DPoP <redacted> x=1\nAuthorization%3A%20Bearer%20<redacted>%26next=1\n",
    ],
    'keys after any non-alphanumeric character' => [
        "-d 'client_secret=fake-x&a=1' {\\\"access_token\\\":\\\"fake-esc\\\"} #access_token=fake-frag&s=1 ;token=fake-semi;x (token=fake-paren) |password=fake-pipe| :token=fake-colon /token=fake-slash &quot;token&quot;:&quot;fake-q&quot;\n",
        "-d 'client_secret=<redacted>&a=1' {\\\"access_token\\\":\\\"<redacted>\\\"} #access_token=<redacted>&s=1 ;token=<redacted>;x (token=<redacted>) |password=<redacted>| :token=<redacted> /token=<redacted> &quot;token&quot;:&quot;<redacted>&quot;\n",
    ],
    'quoted header line without a scheme ends at its quote' => [
        "log 'Authorization: fake-q1 fake-q2' end\n",
        "log 'Authorization: <redacted>' end\n",
    ],
    'camelCase and unseparated key names' => [
        "accessToken=fake-a refreshToken=fake-r clientSecret=fake-c PGPASSWORD=fake-pg MYSQL_PWD=fake-my status=500\n",
        "accessToken=<redacted> refreshToken=<redacted> clientSecret=<redacted> PGPASSWORD=<redacted> MYSQL_PWD=<redacted> status=500\n",
    ],
    'an empty value does not reach the next line' => [
        "password:\nstatus=500\n",
        "password:<redacted>\nstatus=500\n",
    ],
    'closing quote before a brace or bracket' => [
        "{token=fake-b\"} [token=fake-c']\n",
        "{token=<redacted>\"} [token=<redacted>']\n",
    ],
    'every element of a one-line array' => [
        "{\"Authorization\":[\"Bearer fake-a\",\"Basic fake-b\"]} {\"token\":[\"fake-c\",\"fake-d\"]}\n",
        "{\"Authorization\":[\"Bearer <redacted>\"]} {\"token\":[\"<redacted>\"]}\n",
    ],
    'a quoted json key with an unquoted value keeps the rest of the line' => [
        "{\"authorization\":null,\"status\":401} PWD=/home/app OLDPWD=/tmp MYSQL_PWD=fake-my\n",
        "{\"authorization\":<redacted>,\"status\":401} PWD=/home/app OLDPWD=/tmp MYSQL_PWD=<redacted>\n",
    ],
    'a digest header keeps going past an ampersand inside a quoted parameter' => [
        "Authorization: Digest username=\"a&b\", response=\"fake-dg\"\n",
        "Authorization: Digest <redacted>\n",
    ],
    'camelCase ids and a bare quote inside an escaped-quote value' => [
        "chatId=-100123 userId=991 {\\\"token\\\":\\\"fake\"tail\\\"}\n",
        "chatId=<redacted> userId=<redacted> {\\\"token\\\":\\\"<redacted>\\\"}\n",
    ],
    'read boundary' => [
        str_repeat('A', 8175)." access_token=fake-boundary-value&status=502\n",
        str_repeat('A', 8175)." access_token=<redacted>&status=502\n",
    ],
];

foreach ($cases as $name => [$input, $expected]) {
    [$exit, $stdout, $stderr] = runRedactor($script, $input);
    assertRedactor($exit === 0 && $stdout === $expected && $stderr === '', $name);
    [$exit] = runRedactor($script, $expected, ['--check']);
    assertRedactor($exit === 0, "check accepts the redacted output of {$name}");
    okRedactor($name);
}

foreach (['Bearer', 'Basic', 'Token', 'bot'] as $scheme) {
    for ($prefix = 8150; $prefix <= 8200; $prefix++) {
        $padding = str_repeat('A', $prefix);
        $credential = 'fake-boundary-'.strtolower($scheme).'-credential';
        [$exit, $stdout, $stderr] = runRedactor($script, "{$padding} Authorization: {$scheme} {$credential} status=401\n");
        assertRedactor($exit === 0 && $stdout === "{$padding} Authorization: {$scheme} <redacted> status=401\n" && $stderr === '', "authorization {$scheme} across a read boundary at {$prefix}");
        [$exit] = runRedactor($script, $stdout, ['--check']);
        assertRedactor($exit === 0, "check accepts redacted authorization {$scheme} at {$prefix}");
    }
}
okRedactor('authorization scheme across a read boundary');

foreach (['refresh_token=fake-r', 'DB_PASSWORD=fake-db', 'X-Api-Key: fake-x', 'signature=fake-s', 'private_key=fake-p', 'token=fake"tail', '{"Authorization":["Bearer fake-arr"]}', 'Authorization: Digest response="fake-d"', 'Authorization%3A%20Bearer%20fake-pct', '#access_token=fake-frag', 'accessToken=fake-a', 'MYSQL_PWD=fake-my', '{\\"access_token\\":\\"fake-esc\\"}'] as $line) {
    [$exit, $stdout, $stderr] = runRedactor($script, "status=500 {$line} file.php:9\n", ['--check']);
    assertRedactor($exit === 1 && $stdout === '', "check flags {$line}");
}
okRedactor('check flags prefixed and variant keys');

foreach (['{"password":"fake\\"b\\"c FK"}', "{'password':'fake\\'b\\'c FK'}"] as $shape) {
    for ($prefix = 8150; $prefix <= 8200; $prefix++) {
        $padding = str_repeat('A', $prefix);
        [$exit, $stdout] = runRedactor($script, "{$padding} {$shape}\n");
        assertRedactor($exit === 0 && ! str_contains($stdout, 'FK') && ! str_contains($stdout, 'c F'), "escaped quote across a read boundary at {$prefix}");
    }
}
okRedactor('escaped quote across a read boundary');

$started = microtime(true);
[$exit] = runRedactor($script, '123456789:'.str_repeat('A', 6_000_000)."\n".'token='.str_repeat(' ', 2_000_000)."x\n", ['--check']);
assertRedactor($exit === 1 && microtime(true) - $started < 10, 'long deferred matches stay bounded');
okRedactor('long deferred matches stay bounded');

$process = proc_open(
    [PHP_BINARY, '-n', '-d', 'pcre.backtrack_limit=1', '-d', 'pcre.jit=0', $script],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
);
assertRedactor(is_resource($process), 'pattern failure start');
fwrite($pipes[0], "status=500 token=fake-pattern-failure file.php:9\n");
fclose($pipes[0]);
$patternStdout = stream_get_contents($pipes[1]);
$patternStderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
assertRedactor(proc_close($process) === 2 && ! str_contains($patternStdout.$patternStderr, 'fake-pattern-failure') && str_contains($patternStderr, 'pattern failed'), 'pattern failure fails closed');
okRedactor('pattern failure fails closed');

$checkSecret = 'fake-check-secret-value';
[$exit, $stdout, $stderr] = runRedactor($script, "status=500 secret={$checkSecret} file.php:9\n", ['--check']);
assertRedactor($exit === 1, 'check exit');
assertRedactor($stdout === '', 'check stdout');
assertRedactor(str_contains($stderr, 'sensitive output detected'), 'check diagnostic');
assertRedactor(! str_contains($stdout.$stderr, $checkSecret), 'check hides match');
okRedactor('check mode');

$alreadyRedacted = "token=<redacted>&api_key=<redacted> {\"secret\":\"<redacted>\"} Authorization: Bearer <redacted> bot<redacted>/getMe HTTP 200\n";
[$exit, $stdout, $stderr] = runRedactor($script, $alreadyRedacted, ['--check']);
assertRedactor($exit === 0 && $stdout === '' && $stderr === '', 'check accepts redacted log');
okRedactor('check accepts redacted log');

[$exit, $stdout, $stderr] = runRedactor($script, "Authorization: Bearer fake-check-bearer\n", ['--check']);
assertRedactor($exit === 1 && ! str_contains($stdout.$stderr, 'fake-check-bearer'), 'check flags bearer');
okRedactor('check flags bearer');

[$exit, $stdout, $stderr] = runRedactor($script, 'status=200 token=<redacted>', ['--check']);
assertRedactor($exit === 0, 'check accepts a redacted marker at end of input');
okRedactor('check accepts a redacted marker at end of input');

for ($prefix = 8150; $prefix <= 8175; $prefix++) {
    [$exit] = runRedactor($script, str_repeat('A', $prefix).' token=<redacted>%26status=502'."\n", ['--check']);
    assertRedactor($exit === 0, "check accepts a redacted marker before a split %26 at {$prefix}");
}
okRedactor('check accepts a redacted marker before a split %26');

$boundaryRedacted = str_repeat('A', 8181).' token=<redacted>&status=502'."\n";
[$exit, $stdout, $stderr] = runRedactor($script, $boundaryRedacted, ['--check']);
assertRedactor($exit === 0, 'check accepts redacted marker across a read boundary');
okRedactor('check accepts redacted marker across a read boundary');

[$exit, $stdout, $stderr] = runRedactor($script, '', ['--unknown']);
assertRedactor($exit === 2 && $stdout === '' && str_contains($stderr, 'usage error'), 'argument failure');
okRedactor('argument failure');

$largeInput = tempnam(sys_get_temp_dir(), 'redactor-pipe-');
file_put_contents($largeInput, str_repeat("safe operational line\n", 100000));
$process = proc_open(
    ['bash', '-o', 'pipefail', '-c', '"$1" -n "$2" < "$3" | head -c 0', '_', PHP_BINARY, $script, $largeInput],
    [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
);
assertRedactor(is_resource($process), 'closed pipe start');
$closedPipeStdout = stream_get_contents($pipes[1]);
$closedPipeStderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$closedPipeExit = proc_close($process);
unlink($largeInput);
assertRedactor($closedPipeExit === 2 && $closedPipeStdout === '', 'closed pipe exit');
assertRedactor(! str_contains($closedPipeStderr, 'safe operational line'), 'closed pipe diagnostic');
okRedactor('closed pipe');

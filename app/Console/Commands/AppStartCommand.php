<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

class AppStartCommand extends Command
{
    protected $signature = 'app:start
        {--check : Run preflight checks only}
        {--no-vite : Skip the Vite dev server}
        {--timeout=25 : Startup wait timeout in seconds}';

    protected $description = 'Cleanly restart the local EduGames application stack.';

    /**
     * @var array<int, array{label: string, process: Process}>
     */
    private array $runningProcesses = [];

    /**
     * @var array<int, array{pid: int, command: string}>|null
     */
    private ?array $processSnapshot = null;

    public function handle(): int
    {
        $services = $this->services();

        if (! $this->runDependencyPreflight()) {
            return self::FAILURE;
        }

        if ((bool) $this->option('check')) {
            $this->reportCurrentStack($services);

            return self::SUCCESS;
        }

        $this->stopExistingStack($services);

        if (! $this->waitForPortsToBecomeAvailable($services, 10)) {
            return self::FAILURE;
        }

        register_shutdown_function(function (): void {
            $this->stopSpawnedProcesses();
        });

        foreach ($services as $service) {
            $this->startService($service);
        }

        if (! $this->waitForReadiness($services, max(5, (int) $this->option('timeout')))) {
            $this->stopSpawnedProcesses();

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('EduGames local stack is running. Press Ctrl+C to stop all processes.');

        return $this->monitorProcesses();
    }

    private function runDependencyPreflight(): bool
    {
        $this->components->twoColumnDetail('PHP binary', PHP_BINARY);
        $this->components->twoColumnDetail('Node binary', $this->nodeBinary());
        $this->components->twoColumnDetail('NPM binary', $this->npmBinary());
        $this->components->twoColumnDetail('Queue connection', (string) config('queue.default'));
        $this->components->twoColumnDetail('Broadcast connection', (string) config('broadcasting.default'));

        $checks = [
            ['Vendor dependencies', fn () => $this->assertPathExists(base_path('vendor/autoload.php'))],
            ['Node dependencies', fn () => $this->assertPathExists(base_path('node_modules'))],
            ['Node runtime', fn () => $this->assertBinaryWorks([$this->nodeBinary(), '--version'])],
            ['NPM runtime', fn () => $this->assertBinaryWorks([$this->npmBinary(), '--version'])],
            ['Database connection', fn () => $this->checkDatabase()],
            ['Redis connection', fn () => $this->checkRedis()],
        ];

        $failed = false;

        foreach ($checks as [$label, $check]) {
            try {
                $check();
                $this->components->twoColumnDetail($label, 'OK');
            } catch (\Throwable $exception) {
                $failed = true;
                $this->components->twoColumnDetail($label, 'FAILED');
                $this->error($exception->getMessage());
            }
        }

        return ! $failed;
    }

    private function checkDatabase(): void
    {
        DB::connection()->getPdo();
        DB::select('select 1');

        if ((string) config('queue.default') === 'database' && ! Schema::hasTable('jobs')) {
            throw new \RuntimeException('Queue connection is database, but the jobs table is missing.');
        }
    }

    private function checkRedis(): void
    {
        $response = Redis::connection()->ping();

        if (! in_array((string) $response, ['1', 'PONG'], true)) {
            throw new \RuntimeException('Redis ping failed.');
        }
    }

    /**
     * @return array<int, array{
     *     label: string,
     *     command: array<int, string>,
     *     health: string,
     *     health_mode: string,
     *     match: array<int, string>,
     *     host?: string,
     *     port?: int
     * }>
     */
    private function services(): array
    {
        $php = PHP_BINARY;
        $artisan = base_path('artisan');
        $appUrl = $this->appUrl();
        $appHost = (string) ($appUrl['host'] ?: '127.0.0.1');
        $appPort = $appUrl['port'];
        $reverbHost = (string) config('reverb.servers.reverb.host', '127.0.0.1');
        $reverbPort = (int) config('reverb.servers.reverb.port', 8080);
        $gameHost = (string) config('edugames.game_online.host', '127.0.0.1');
        $gamePort = (int) config('edugames.game_online.port', 3100);
        $quizHost = (string) config('edugames.online_quiz.host', '127.0.0.1');
        $quizPort = (int) config('edugames.online_quiz.port', 3200);
        $chessHost = (string) config('chess.host', '127.0.0.1');
        $chessPort = (int) config('chess.port', 3300);

        $services = [
            [
                'label' => 'serve',
                'command' => [$php, $artisan, 'serve', '--host='.$appHost, '--port='.$appPort],
                'health' => sprintf('http://%s:%d/up', $this->localhostAlias($appHost), $appPort),
                'health_mode' => 'http',
                'match' => ['artisan serve', 'resources/server.php', sprintf('-S %s:%d', $appHost, $appPort)],
                'host' => $appHost,
                'port' => $appPort,
            ],
            [
                'label' => 'queue',
                'command' => [$php, $artisan, 'queue:work', '--sleep=1', '--tries=1', '--timeout=60'],
                'health' => 'process',
                'health_mode' => 'process',
                'match' => ['artisan queue:work'],
            ],
            [
                'label' => 'schedule',
                'command' => [$php, $artisan, 'schedule:work'],
                'health' => 'process',
                'health_mode' => 'process',
                'match' => ['artisan schedule:work'],
            ],
            [
                'label' => 'reverb',
                'command' => [$php, $artisan, 'reverb:start', '--host='.$reverbHost, '--port='.$reverbPort],
                'health' => sprintf('tcp://%s:%d', $this->localhostAlias($reverbHost), $reverbPort),
                'health_mode' => 'tcp',
                'match' => ['artisan reverb:start'],
                'host' => $reverbHost,
                'port' => $reverbPort,
            ],
            [
                'label' => 'online-game',
                'command' => [$this->nodeBinary(), base_path('realtime/online-game-server.cjs')],
                'health' => sprintf('http://%s:%d/healthz', $this->localhostAlias($gameHost), $gamePort),
                'health_mode' => 'http',
                'match' => ['realtime/online-game-server.cjs'],
                'host' => $gameHost,
                'port' => $gamePort,
            ],
            [
                'label' => 'online-quiz',
                'command' => [$this->nodeBinary(), base_path('realtime/online-quiz-server.cjs')],
                'health' => sprintf('http://%s:%d/healthz', $this->localhostAlias($quizHost), $quizPort),
                'health_mode' => 'http',
                'match' => ['realtime/online-quiz-server.cjs'],
                'host' => $quizHost,
                'port' => $quizPort,
            ],
        ];

        if ((bool) config('chess.enabled')) {
            $services[] = [
                'label' => 'chess',
                'command' => [$this->nodeBinary(), base_path('realtime/chess-server.cjs')],
                'health' => sprintf('http://%s:%d/healthz', $this->localhostAlias($chessHost), $chessPort),
                'health_mode' => 'http',
                'match' => ['realtime/chess-server.cjs'],
                'host' => $chessHost,
                'port' => $chessPort,
            ];
        }

        if (! (bool) $this->option('no-vite')) {
            $services[] = [
                'label' => 'vite',
                'command' => [$this->npmBinary(), 'run', 'dev', '--', '--host', '127.0.0.1'],
                'health' => 'tcp://127.0.0.1:5173',
                'health_mode' => 'tcp',
                'match' => ['vite/bin/vite.js', 'npm-cli.js" run dev -- --host 127.0.0.1', 'npm.cmd" run dev -- --host 127.0.0.1'],
                'host' => '127.0.0.1',
                'port' => 5173,
            ];
        }

        return $services;
    }

    /**
     * @param  array<int, array{label: string, health: string, health_mode: string}>  $services
     */
    private function reportCurrentStack(array $services): void
    {
        foreach ($services as $service) {
            $this->components->twoColumnDetail(
                $service['label'],
                $this->isReady($service['health_mode'], $service['health']) ? 'ready' : 'not ready'
            );
        }
    }

    /**
     * @param  array<int, array{label: string, match: array<int, string>, host?: string, port?: int}>  $services
     */
    private function stopExistingStack(array $services): void
    {
        $pids = [];

        foreach ($services as $service) {
            foreach ($this->matchingServicePids($service) as $pid) {
                $pids[$pid] = $service['label'];
            }
        }

        foreach ($this->reservedPorts($services) as $binding) {
            foreach ($this->portOwnerPids((int) $binding['port']) as $pid) {
                $pids[$pid] = $binding['label'];
            }
        }

        unset($pids[getmypid()]);

        if ($pids === []) {
            $this->components->twoColumnDetail('Existing local stack', 'none');

            return;
        }

        foreach ($pids as $pid => $label) {
            $this->components->twoColumnDetail($label.' old PID', (string) $pid);
            $this->terminateProcess((int) $pid);
        }

        $this->processSnapshot = null;
    }

    /**
     * @param  array<int, array{label: string, host?: string, port?: int}>  $services
     */
    private function waitForPortsToBecomeAvailable(array $services, int $timeoutSeconds): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;

        do {
            $busy = [];

            foreach ($this->reservedPorts($services) as $binding) {
                if (! $this->portIsAvailable($binding['host'], $binding['port'])) {
                    $busy[] = $binding['label'].'('.$binding['port'].')';
                }
            }

            if ($busy === []) {
                $this->components->twoColumnDetail('Service ports', 'OK');

                return true;
            }

            usleep(250000);
        } while (microtime(true) < $deadline);

        $this->error('Ports are still busy: '.implode(', ', $busy));

        return false;
    }

    /**
     * @param  array{label: string, command: array<int, string>}  $service
     */
    private function startService(array $service): void
    {
        $this->line(sprintf('<fg=cyan>[%s]</> starting', $service['label']));

        $process = new Process($service['command'], base_path());
        $process->setTimeout(null);
        $process->start(function (string $type, string $buffer) use ($service): void {
            $prefix = $type === Process::ERR ? 'error=1;' : '';
            $lines = preg_split("/(\r\n|\n|\r)/", rtrim($buffer), -1, PREG_SPLIT_NO_EMPTY);

            foreach ($lines ?: [] as $line) {
                $this->output->writeln(sprintf('<fg=gray;%s>[%s]</> %s', $prefix, $service['label'], $line));
            }
        });

        $this->runningProcesses[] = [
            'label' => $service['label'],
            'process' => $process,
        ];
    }

    /**
     * @param  array<int, array{label: string, health: string, health_mode: string}>  $services
     */
    private function waitForReadiness(array $services, int $timeoutSeconds): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;
        $pending = array_column($services, null, 'label');

        while ($pending !== [] && microtime(true) < $deadline) {
            foreach ($pending as $label => $service) {
                $process = $this->processByLabel($label);

                if (! $process || ! $process->isRunning()) {
                    $this->error(sprintf('%s stopped before it became ready.', $label));

                    return false;
                }

                if ($this->isReady($service['health_mode'], $service['health'])) {
                    $this->components->twoColumnDetail($label, 'ready');
                    unset($pending[$label]);
                }
            }

            usleep(250000);
        }

        if ($pending !== []) {
            $this->error('Startup timed out for: '.implode(', ', array_keys($pending)));

            return false;
        }

        return true;
    }

    private function monitorProcesses(): int
    {
        while (true) {
            foreach ($this->runningProcesses as $entry) {
                $process = $entry['process'];

                if ($process->isRunning()) {
                    continue;
                }

                $this->error(sprintf(
                    '%s exited with code %s.',
                    $entry['label'],
                    (string) $process->getExitCode()
                ));

                $this->stopSpawnedProcesses($entry['label']);

                return self::FAILURE;
            }

            usleep(500000);
        }
    }

    private function stopSpawnedProcesses(?string $except = null): void
    {
        foreach ($this->runningProcesses as $entry) {
            if ($except !== null && $entry['label'] === $except) {
                continue;
            }

            if ($entry['process']->isRunning()) {
                $entry['process']->stop(3);
            }
        }
    }

    private function assertPathExists(string $path): void
    {
        if (! file_exists($path)) {
            throw new \RuntimeException(sprintf('Required path is missing: %s', $path));
        }
    }

    /**
     * @param  array<int, string>  $command
     */
    private function assertBinaryWorks(array $command): void
    {
        $process = new Process($command, base_path());
        $process->setTimeout(10);
        $process->mustRun();
    }

    /**
     * @param  array<int, array{label: string, host?: string, port?: int}>  $services
     * @return array<int, array{label: string, host: string, port: int}>
     */
    private function reservedPorts(array $services): array
    {
        $ports = [];

        foreach ($services as $service) {
            if (! isset($service['host'], $service['port'])) {
                continue;
            }

            $ports[] = [
                'label' => $service['label'],
                'host' => (string) $service['host'],
                'port' => (int) $service['port'],
            ];
        }

        return $ports;
    }

    /**
     * @return array{host: string|null, port: int}
     */
    private function appUrl(): array
    {
        $url = (string) config('app.url', 'http://127.0.0.1:8000');
        $host = parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);
        $scheme = (string) (parse_url($url, PHP_URL_SCHEME) ?: 'http');

        if (! is_int($port)) {
            $port = $scheme === 'https' ? 443 : 80;
        }

        return [
            'host' => is_string($host) ? $host : null,
            'port' => $port,
        ];
    }

    private function nodeBinary(): string
    {
        return 'node';
    }

    private function npmBinary(): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? 'npm.cmd' : 'npm';
    }

    private function localhostAlias(string $host): string
    {
        return in_array($host, ['0.0.0.0', '::', '::0'], true) ? '127.0.0.1' : $host;
    }

    private function processByLabel(string $label): ?Process
    {
        foreach ($this->runningProcesses as $entry) {
            if ($entry['label'] === $label) {
                return $entry['process'];
            }
        }

        return null;
    }

    /**
     * @param  array{match: array<int, string>}  $service
     * @return array<int, int>
     */
    private function matchingServicePids(array $service): array
    {
        $pids = [];

        foreach ($this->systemProcesses() as $process) {
            $command = $this->normalizeCommandLine($process['command']);

            if (! str_contains($command, $this->normalizeCommandLine(base_path()))) {
                continue;
            }

            foreach ($service['match'] as $fragment) {
                if (str_contains($command, $this->normalizeCommandLine($fragment))) {
                    $pids[] = $process['pid'];
                    break;
                }
            }
        }

        return array_values(array_unique($pids));
    }

    /**
     * @return array<int, array{pid: int, command: string}>
     */
    private function systemProcesses(): array
    {
        if ($this->processSnapshot !== null) {
            return $this->processSnapshot;
        }

        $this->processSnapshot = DIRECTORY_SEPARATOR === '\\'
            ? $this->windowsProcesses()
            : $this->unixProcesses();

        return $this->processSnapshot;
    }

    /**
     * @return array<int, array{pid: int, command: string}>
     */
    private function windowsProcesses(): array
    {
        $process = new Process(['cmd.exe', '/d', '/c', 'wmic process get ProcessId,CommandLine /format:csv'], base_path());
        $process->setTimeout(10);
        $process->mustRun();
        $lines = preg_split("/(\r\n|\n|\r)/", trim($process->getOutput()));

        return array_values(array_filter(array_map(function (string $line): ?array {
            $row = str_getcsv($line);

            if (count($row) < 3 || $row[0] === 'Node') {
                return null;
            }

            $pid = (int) ($row[2] ?? 0);
            $commandLine = trim((string) ($row[1] ?? ''));

            if ($pid <= 0 || $commandLine === '') {
                return null;
            }

            return [
                'pid' => $pid,
                'command' => $commandLine,
            ];
        }, $lines ?: [])));
    }

    /**
     * @return array<int, array{pid: int, command: string}>
     */
    private function unixProcesses(): array
    {
        $process = new Process(['ps', '-axo', 'pid=,command='], base_path());
        $process->setTimeout(10);
        $process->mustRun();
        $rows = preg_split("/(\r\n|\n|\r)/", trim($process->getOutput()));

        return array_values(array_filter(array_map(function (string $row): ?array {
            if (! preg_match('/^\s*(\d+)\s+(.*)$/', $row, $matches)) {
                return null;
            }

            return [
                'pid' => (int) $matches[1],
                'command' => trim($matches[2]),
            ];
        }, $rows ?: [])));
    }

    /**
     * @return array<int, int>
     */
    private function portOwnerPids(int $port): array
    {
        return DIRECTORY_SEPARATOR === '\\'
            ? $this->windowsPortOwnerPids($port)
            : $this->unixPortOwnerPids($port);
    }

    /**
     * @return array<int, int>
     */
    private function windowsPortOwnerPids(int $port): array
    {
        $process = new Process(['cmd.exe', '/d', '/c', 'netstat -ano -p tcp'], base_path());
        $process->setTimeout(10);
        $process->mustRun();
        $pids = [];

        foreach (preg_split("/(\r\n|\n|\r)/", trim($process->getOutput())) ?: [] as $line) {
            if (! preg_match('/^\s*TCP\s+\S+:'.preg_quote((string) $port, '/').'\s+\S+\s+LISTENING\s+(\d+)\s*$/i', $line, $matches)) {
                continue;
            }

            $pids[] = (int) $matches[1];
        }

        return array_values(array_unique(array_filter($pids)));
    }

    /**
     * @return array<int, int>
     */
    private function unixPortOwnerPids(int $port): array
    {
        $process = new Process(['sh', '-lc', 'lsof -nP -ti tcp:'.((int) $port).' 2>/dev/null || true'], base_path());
        $process->setTimeout(10);
        $process->run();
        $pids = array_map('intval', preg_split("/(\r\n|\n|\r)/", trim($process->getOutput())) ?: []);

        return array_values(array_unique(array_filter($pids)));
    }

    private function terminateProcess(int $pid): void
    {
        if ($pid <= 0 || $pid === getmypid()) {
            return;
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            (new Process(['cmd.exe', '/d', '/c', 'taskkill /PID '.((int) $pid).' /T /F'], base_path()))->run();

            return;
        }

        (new Process(['kill', '-TERM', (string) $pid], base_path()))->run();
        usleep(500000);

        if ($this->pidIsRunning($pid)) {
            (new Process(['kill', '-KILL', (string) $pid], base_path()))->run();
        }
    }

    private function pidIsRunning(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }

        if (DIRECTORY_SEPARATOR !== '\\' && function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }

        $process = new Process(['cmd.exe', '/d', '/c', 'tasklist /FI "PID eq '.((int) $pid).'" /FO CSV /NH'], base_path());
        $process->setTimeout(10);
        $process->run();

        return $process->isSuccessful()
            && trim($process->getOutput()) !== ''
            && ! str_contains($process->getOutput(), 'No tasks are running');
    }

    private function normalizeCommandLine(string $value): string
    {
        return str_replace('\\', '/', $value);
    }

    private function portIsAvailable(string $host, int $port): bool
    {
        $socket = @stream_socket_server(sprintf('tcp://%s:%d', $host, $port), $errno, $error);

        if ($socket === false) {
            return false;
        }

        fclose($socket);

        return true;
    }

    private function isReady(string $mode, string $target): bool
    {
        return match ($mode) {
            'http' => $this->httpReady($target),
            'tcp' => $this->tcpReady($target),
            'process' => true,
            default => false,
        };
    }

    private function httpReady(string $url): bool
    {
        try {
            $response = Http::connectTimeout(2)->timeout(5)->get($url);

            return $response->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    private function tcpReady(string $target): bool
    {
        $socket = @stream_socket_client($target, $errno, $error, 1);

        if ($socket === false) {
            return false;
        }

        fclose($socket);

        return true;
    }
}

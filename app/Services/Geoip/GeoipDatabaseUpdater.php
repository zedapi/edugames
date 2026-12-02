<?php

namespace App\Services\Geoip;

use FilesystemIterator;
use GeoIp2\Database\Reader;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

class GeoipDatabaseUpdater
{
    private const MIN_ARCHIVE_BYTES = 1024;

    public function isConfigured(): bool
    {
        return $this->accountId() !== '' && $this->licenseKey() !== '';
    }

    /**
     * @return array<string, string>
     */
    public function editions(): array
    {
        $editions = [];

        foreach ((array) config('geoip.update.editions', []) as $edition => $path) {
            $edition = trim((string) $edition);
            $path = trim((string) $path);

            if ($edition !== '' && $path !== '') {
                $editions[$edition] = $path;
            }
        }

        return $editions;
    }

    /**
     * @return array<string, mixed>
     */
    public function update(string $edition, bool $force = false): array
    {
        $target = $this->editions()[$edition] ?? null;

        if ($target === null) {
            throw new GeoipUpdateException("Unknown GeoIP edition [{$edition}].", 'unknown_edition');
        }

        $workDirectory = $this->makeWorkDirectory($target, $edition);

        try {
            $archive = $workDirectory.DIRECTORY_SEPARATOR.'download.tar.gz';
            $lastModified = $this->download($edition, $archive, $force ? null : $this->currentVersionTime($target));

            if ($lastModified === false) {
                return $this->result($edition, 'unchanged', $target);
            }

            $this->verifyChecksum($edition, $archive);

            $database = $this->extractDatabase($archive, $workDirectory, $edition);
            $buildEpoch = $this->validateDatabase($database, $edition);

            if (is_file($target) && hash_file('sha256', $target) === hash_file('sha256', $database)) {
                $this->stampVersionTime($target, $lastModified);

                return $this->result($edition, 'unchanged', $target, $buildEpoch);
            }

            $this->install($database, $target);
            $this->stampVersionTime($target, $lastModified);

            Log::info('geoip.database.updated', [
                'edition' => $edition,
                'build_epoch' => $buildEpoch,
                'bytes' => (int) filesize($target),
            ]);

            return $this->result($edition, 'updated', $target, $buildEpoch);
        } finally {
            $this->deleteDirectory($workDirectory);
        }
    }

    /**
     * @return int|null|false Last-Modified timestamp, null when unknown, false when the remote copy is unchanged.
     */
    private function download(string $edition, string $archivePath, ?int $notModifiedSince): int|null|false
    {
        $request = $this->request();

        if ($notModifiedSince !== null) {
            $request = $request->withHeaders([
                'If-Modified-Since' => gmdate('D, d M Y H:i:s', $notModifiedSince).' GMT',
            ]);
        }

        $response = $request->sink($archivePath)->get($this->downloadUrl($edition), ['suffix' => 'tar.gz']);

        if ($response->status() === 304) {
            return false;
        }

        if ($response->failed()) {
            throw new GeoipUpdateException("MaxMind rejected the [{$edition}] download with HTTP {$response->status()}.", 'download_rejected', $response->status());
        }

        if (! is_file($archivePath) || filesize($archivePath) < self::MIN_ARCHIVE_BYTES) {
            throw new GeoipUpdateException("MaxMind returned an unusable [{$edition}] archive.", 'archive_unusable');
        }

        return $this->parseHttpDate($response->header('Last-Modified'));
    }

    private function verifyChecksum(string $edition, string $archivePath): void
    {
        $response = $this->request()->get($this->downloadUrl($edition), ['suffix' => 'tar.gz.sha256']);

        if ($response->failed()) {
            throw new GeoipUpdateException("MaxMind rejected the [{$edition}] checksum request with HTTP {$response->status()}.", 'checksum_rejected', $response->status());
        }

        $expected = strtolower((string) strtok(trim($response->body()), " \t\n"));

        if (preg_match('/^[a-f0-9]{64}$/', $expected) !== 1) {
            throw new GeoipUpdateException("MaxMind returned a malformed [{$edition}] checksum.", 'checksum_malformed');
        }

        if (! hash_equals($expected, (string) hash_file('sha256', $archivePath))) {
            throw new GeoipUpdateException("Checksum mismatch for [{$edition}]; the download was not installed.", 'checksum_mismatch');
        }
    }

    private function extractDatabase(string $archivePath, string $workDirectory, string $edition): string
    {
        $extractDirectory = $workDirectory.DIRECTORY_SEPARATOR.'extracted';

        try {
            (new PharData($archivePath))->extractTo($extractDirectory, null, true);
        } catch (Throwable $exception) {
            throw new GeoipUpdateException("Unable to extract the [{$edition}] archive.", 'archive_extract_failed', previous: $exception);
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($extractDirectory, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'mmdb') {
                return $file->getPathname();
            }
        }

        throw new GeoipUpdateException("The [{$edition}] archive does not contain a .mmdb database.", 'archive_missing_database');
    }

    private function validateDatabase(string $path, string $edition): ?int
    {
        try {
            $reader = new Reader($path);
            $metadata = $reader->metadata();
            $databaseType = (string) $metadata->databaseType;
            $buildEpoch = (int) $metadata->buildEpoch;
            $reader->close();
        } catch (Throwable $exception) {
            throw new GeoipUpdateException("The downloaded [{$edition}] database is not readable.", 'database_unreadable', previous: $exception);
        }

        if (strcasecmp($databaseType, $edition) !== 0) {
            throw new GeoipUpdateException("The downloaded database is [{$databaseType}] but [{$edition}] was requested.", 'database_type_mismatch');
        }

        return $buildEpoch > 0 ? $buildEpoch : null;
    }

    private function install(string $source, string $target): void
    {
        $directory = dirname($target);

        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new GeoipUpdateException("Unable to create the GeoIP directory [{$directory}].", 'directory_create_failed');
        }

        $backup = $target.'.previous';

        if (is_file($target)) {
            if (is_file($backup)) {
                unlink($backup);
            }

            if (! rename($target, $backup)) {
                throw new GeoipUpdateException("Unable to set the current database aside at [{$target}].", 'install_set_aside_failed');
            }
        }

        if (! rename($source, $target)) {
            if (is_file($backup)) {
                rename($backup, $target);
            }

            throw new GeoipUpdateException("Unable to install the downloaded database at [{$target}].", 'install_failed');
        }

        if (is_file($backup)) {
            unlink($backup);
        }
    }

    private function currentVersionTime(string $target): ?int
    {
        if (! is_file($target)) {
            return null;
        }

        $timestamp = filemtime($target);

        return $timestamp !== false && $timestamp > 0 ? $timestamp : null;
    }

    private function stampVersionTime(string $target, ?int $timestamp): void
    {
        if ($timestamp !== null && is_file($target)) {
            touch($target, $timestamp);
        }
    }

    private function parseHttpDate(?string $header): ?int
    {
        $header = trim((string) $header);

        if ($header === '') {
            return null;
        }

        $timestamp = strtotime($header);

        return $timestamp !== false && $timestamp > 0 ? $timestamp : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function result(string $edition, string $status, string $target, ?int $buildEpoch = null): array
    {
        return [
            'edition' => $edition,
            'status' => $status,
            'path' => $target,
            'bytes' => is_file($target) ? (int) filesize($target) : 0,
            'build_epoch' => $buildEpoch,
        ];
    }

    private function request(): PendingRequest
    {
        $request = Http::withBasicAuth($this->accountId(), $this->licenseKey())
            ->connectTimeout((int) config('geoip.update.connect_timeout', 15))
            ->timeout((int) config('geoip.update.timeout', 600))
            ->retry(2, 3000, throw: false);

        $caBundle = trim((string) config('geoip.update.ca_bundle'));

        return $caBundle !== '' ? $request->withOptions(['verify' => $caBundle]) : $request;
    }

    private function downloadUrl(string $edition): string
    {
        $baseUrl = rtrim(trim((string) config('geoip.update.base_url')), '/');

        if (! str_starts_with(strtolower($baseUrl), 'https://')) {
            throw new GeoipUpdateException('The MaxMind download endpoint must use HTTPS.', 'endpoint_not_https');
        }

        return $baseUrl.'/'.rawurlencode($edition).'/download';
    }

    private function makeWorkDirectory(string $target, string $edition): string
    {
        $parent = dirname($target);

        if (! is_dir($parent) && ! mkdir($parent, 0755, true) && ! is_dir($parent)) {
            throw new GeoipUpdateException("Unable to create the GeoIP directory [{$parent}].", 'directory_create_failed');
        }

        $directory = $parent.DIRECTORY_SEPARATOR.'.update-'.preg_replace('/[^A-Za-z0-9_-]/', '', $edition).'-'.bin2hex(random_bytes(4));

        if (! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new GeoipUpdateException("Unable to create the GeoIP work directory [{$directory}].", 'work_directory_create_failed');
        }

        return $directory;
    }

    private function deleteDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($directory);
    }

    private function accountId(): string
    {
        return trim((string) config('geoip.update.account_id'));
    }

    private function licenseKey(): string
    {
        return trim((string) config('geoip.update.license_key'));
    }
}

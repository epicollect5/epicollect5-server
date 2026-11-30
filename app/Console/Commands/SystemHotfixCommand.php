<?php

namespace ec5\Console\Commands;

use Illuminate\Cache\Lock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

class SystemHotfixCommand extends Command
{
    protected $signature = 'system:hotfix
        {target : Target to hotfix: pwa|fb|dw}
        {--release= : Release version label for downloaded archive name}
        {--rollback= : Roll back to a stored local release version}
        {--dry-run : Validate and report actions without modifying files}';

    protected $description = 'Hotfix PWA/formbuilder/dataviewer from a versioned release archive';

    public function handle(): int
    {
        $targets = $this->targetMap();
        $target = (string) $this->argument('target');

        if (!isset($targets[$target])) {
            $this->error('Invalid target "' . $target . '". Accepted targets: pwa|fb|dw.');
            return 1;
        }

        $config = $targets[$target];
        $rollbackVersion = $this->option('rollback');
        $isDryRun = (bool) $this->option('dry-run');

        $releaseVersion = $this->option('release');
        $hasRollback = $rollbackVersion !== null && trim((string) $rollbackVersion) !== '';
        $hasRelease = $releaseVersion !== null && trim((string) $releaseVersion) !== '';

        if ($hasRollback && $hasRelease) {
            $this->error('Use either --rollback or --release, not both.');
            return 1;
        }

        //single-operator tool: a second invocation while one is running bails out
        $lock = null;
        try {
            $lock = $this->acquireLock($target);

            return $hasRollback
                ? $this->handleRollback($target, $config, trim((string) $rollbackVersion), $isDryRun)
                : $this->handleDownload($target, $config, $isDryRun);
        } catch (Throwable $e) {
            Log::error('system:hotfix failed', [
                'target' => $target,
                'mode' => $hasRollback ? 'rollback' : 'download',
                'error' => $e->getMessage(),
            ]);
            $this->error($e->getMessage());
            return 1;
        } finally {
            $lock?->release();
        }
    }

    /**
     * @param array{env: string, config: string, dest: string, releases: string, prefix: string, marker: string} $config
     */
    private function handleDownload(string $target, array $config, bool $isDryRun): int
    {
        $url = (string) config($config['config'], '');
        if ($url === '') {
            $this->error('Missing required env var ' . $config['env'] . '.');
            return 1;
        }

        $version = $this->resolveVersion($url);
        if ($version === null) {
            $this->error('Unable to infer version from URL. Pass --release={version}.');
            return 1;
        }

        $tempWorkspace = $this->createTempWorkspace($target);
        $archivePath = $tempWorkspace . DIRECTORY_SEPARATOR . $config['prefix'] . '-' . $version . '.tar.gz';

        try {
            $this->info('Mode: download');
            $this->line('Target: ' . $target);
            $this->line('Version: ' . $version);
            $this->line('URL: ' . $url);
            $this->line('Destination: ' . $config['dest']);
            $this->line('Archive: ' . $archivePath);

            $this->downloadArchive($url, $archivePath);
            $sourceDir = $this->extractAndLocateSource($archivePath, $tempWorkspace, $config);

            if ($isDryRun) {
                $this->info('Dry run: validation passed, no files modified.');
                return 0;
            }

            //store the archive first: a failed copy must not leave the live
            //build switched without the release needed to roll it back
            $releaseArchivePath = $this->storeReleaseArchive($archivePath, $config, $version);
            $this->atomicReplace($sourceDir, $config['dest']);

            Log::info('system:hotfix applied', [
                'target' => $target,
                'mode' => 'download',
                'version' => $version,
                'url' => $this->safeUrlForLog($url),
                'release_archive' => $releaseArchivePath,
                'destination' => $config['dest'],
            ]);

            $this->info('Hotfix applied successfully for ' . $target . ' version ' . $version . '.');
            $this->line('Stored release archive: ' . $releaseArchivePath);
            return 0;
        } catch (Throwable $e) {
            Log::error('system:hotfix failed', [
                'target' => $target,
                'mode' => 'download',
                'version' => $version,
                'url' => $this->safeUrlForLog($url),
                'error' => $e->getMessage(),
            ]);
            $this->error($e->getMessage());
            return 1;
        } finally {
            File::deleteDirectory($tempWorkspace);
        }
    }

    /**
     * @param array{env: string, config: string, dest: string, releases: string, prefix: string, marker: string} $config
     */
    private function handleRollback(string $target, array $config, string $version, bool $isDryRun): int
    {
        $archivePath = $this->releaseArchivePath($config, $version);

        try {
            if (!is_file($archivePath)) {
                $this->error('Rollback archive not found: ' . $archivePath);
                return 1;
            }

            $tempWorkspace = $this->createTempWorkspace($target);

            try {
                $this->info('Mode: rollback');
                $this->line('Target: ' . $target);
                $this->line('Version: ' . $version);
                $this->line('Archive: ' . $archivePath);
                $this->line('Destination: ' . $config['dest']);

                $sourceDir = $this->extractAndLocateSource($archivePath, $tempWorkspace, $config);

                if ($isDryRun) {
                    $this->info('Dry run: validation passed, no files modified.');
                    return 0;
                }

                $this->atomicReplace($sourceDir, $config['dest']);

                Log::info('system:hotfix rollback applied', [
                    'target' => $target,
                    'mode' => 'rollback',
                    'version' => $version,
                    'archive' => $archivePath,
                    'destination' => $config['dest'],
                ]);

                $this->info('Rollback applied successfully for ' . $target . ' version ' . $version . '.');
                return 0;
            } finally {
                File::deleteDirectory($tempWorkspace);
            }
        } catch (Throwable $e) {
            Log::error('system:hotfix rollback failed', [
                'target' => $target,
                'mode' => 'rollback',
                'version' => $version,
                'archive' => $archivePath,
                'error' => $e->getMessage(),
            ]);
            $this->error($e->getMessage());
            return 1;
        }
    }

    /**
     * @return array<string, array{env: string, config: string, dest: string, releases: string, prefix: string, marker: string}>
     */
    private function targetMap(): array
    {
        return [
            'pwa' => [
                'env' => 'HOTFIX_PWA_URL',
                'config' => 'epicollect.setup.hotfix.pwa_url',
                'dest' => public_path('pwa'),
                'releases' => public_path('hotfix-releases/pwa'),
                'prefix' => 'pwa',
                'marker' => '.vite/manifest.json',
            ],
            'fb' => [
                'env' => 'HOTFIX_FORMBUILDER_URL',
                'config' => 'epicollect.setup.hotfix.formbuilder_url',
                'dest' => public_path('formbuilder'),
                'releases' => public_path('hotfix-releases/fb'),
                'prefix' => 'fb',
                'marker' => 'js/formbuilder.js',
            ],
            'dw' => [
                'env' => 'HOTFIX_DATAVIEWER_URL',
                'config' => 'epicollect.setup.hotfix.dataviewer_url',
                'dest' => public_path('dataviewer'),
                'releases' => public_path('hotfix-releases/dw'),
                'prefix' => 'dv',
                'marker' => 'js/dataviewer.js',
            ],
        ];
    }

    /**
     * @throws \RuntimeException when another run holds the lock
     */
    private function acquireLock(string $target): Lock
    {
        $lock = Cache::lock(
            'system-hotfix-' . $target,
            (int) config('epicollect.setup.locks.duration_system_hotfix_lock', 300)
        );

        if (!$lock->get()) {
            throw new \RuntimeException('Another hotfix operation is already running for target ' . $target . '.');
        }

        return $lock;
    }

    private function resolveVersion(string $url): ?string
    {
        $optionVersion = $this->option('release');
        if ($optionVersion !== null && trim((string) $optionVersion) !== '') {
            return trim($optionVersion);
        }

        $path = (string) parse_url($url, PHP_URL_PATH);
        $filename = basename($path);
        if (preg_match('/^(pwa|fb|dv)-(.+)\.tar\.gz$/', $filename, $matches) === 1) {
            return $matches[2];
        }

        return null;
    }

    private function createTempWorkspace(string $target): string
    {
        $base = storage_path('app/tmp/hotfix');
        File::ensureDirectoryExists($base);
        $workspace = $base . DIRECTORY_SEPARATOR . $target . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(4));
        File::ensureDirectoryExists($workspace);
        return $workspace;
    }

    private function downloadArchive(string $url, string $archivePath): void
    {
        $timeout = (int) config('epicollect.setup.hotfix.http_timeout', 60);
        $response = Http::timeout($timeout)
            ->retry(2, 1000)
            ->withOptions(['sink' => $archivePath])
            ->get($url);

        if (!$response->successful()) {
            throw new \RuntimeException('Failed to download archive. HTTP status: ' . $response->status());
        }

        if (!is_file($archivePath) || filesize($archivePath) === 0) {
            throw new \RuntimeException('Downloaded archive is empty: ' . $archivePath);
        }
    }

    /**
     * @param array{env: string, config: string, dest: string, releases: string, prefix: string, marker: string} $config
     */
    private function extractAndLocateSource(string $archivePath, string $tempWorkspace, array $config): string
    {
        $extractDir = $tempWorkspace . DIRECTORY_SEPARATOR . 'extract';
        File::ensureDirectoryExists($extractDir);

        $this->extractTarGz($archivePath, $extractDir);
        $sourceDir = $this->locateSourceDir($extractDir, $config);
        $this->validateMarker($sourceDir, $config['marker']);

        return $sourceDir;
    }

    private function extractTarGz(string $archivePath, string $extractDir): void
    {
        $timeout = (int) config('epicollect.setup.hotfix.http_timeout', 60);
        $command = 'tar -xzf ' . escapeshellarg($archivePath) . ' -C ' . escapeshellarg($extractDir);
        $result = Process::timeout($timeout)->run($command);

        if (!$result->successful()) {
            throw new \RuntimeException('Unable to extract archive with tar: ' . trim($result->errorOutput() . ' ' . $result->output()));
        }

        $this->assertNoPathTraversal($extractDir);
    }

    private function assertNoPathTraversal(string $extractDir): void
    {
        $realExtractDir = realpath($extractDir);
        if ($realExtractDir === false) {
            throw new \RuntimeException('Unable to resolve extraction directory: ' . $extractDir);
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($extractDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            $path = $item->getPathname();
            $realPath = realpath($path);
            if ($realPath === false) {
                continue;
            }

            if ($item->isLink()) {
                throw new \RuntimeException('Archive contains unsupported symlink: ' . $path);
            }

            if (!str_starts_with($realPath, $realExtractDir . DIRECTORY_SEPARATOR) && $realPath !== $realExtractDir) {
                throw new \RuntimeException('Archive contains path traversal: ' . $path);
            }
        }
    }

    /**
     * @param array{env: string, config: string, dest: string, releases: string, prefix: string, marker: string} $config
     */
    private function locateSourceDir(string $extractDir, array $config): string
    {
        $targetBasename = basename($config['dest']);
        $marker = $config['marker'];

        //release archives ship a flat build root; the nested public/{target}
        //variant is the only other layout accepted
        $candidates = [
            $extractDir,
            $extractDir . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . $targetBasename,
        ];

        foreach ($candidates as $candidate) {
            if (is_dir($candidate) && is_file($candidate . DIRECTORY_SEPARATOR . $marker)) {
                return $candidate;
            }
        }

        throw new \RuntimeException('Required marker file missing in archive: ' . $marker);
    }

    private function validateMarker(string $sourceDir, string $marker): void
    {
        $markerPath = $sourceDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $marker);
        if (!is_file($markerPath)) {
            throw new \RuntimeException('Required marker file missing in archive: ' . $marker);
        }

        if ($marker !== '.vite/manifest.json') {
            return;
        }

        //the shell reads the manifest at request time: publishing an unparsable
        //one, or one whose html entry is not shipped, breaks every PWA page
        $manifest = json_decode((string) file_get_contents($markerPath), true);
        if (!is_array($manifest)) {
            throw new \RuntimeException('PWA manifest is not valid JSON: ' . $marker);
        }

        $entryFile = $manifest['index.html']['file'] ?? null;
        if (!is_string($entryFile) || $entryFile === '') {
            throw new \RuntimeException('PWA manifest has no index.html entry file: ' . $marker);
        }

        $entryPath = $sourceDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entryFile);
        if (!is_file($entryPath)) {
            throw new \RuntimeException('PWA manifest entry file missing in archive: ' . $entryFile);
        }

        //an entry resolving outside the build would pass the is_file check while
        //shipping nothing the shell can load: require containment after resolution
        $resolvedSourceDir = realpath($sourceDir);
        $resolvedEntryPath = realpath($entryPath);
        if ($resolvedSourceDir === false || $resolvedEntryPath === false) {
            throw new \RuntimeException('Unable to resolve PWA manifest entry path: ' . $entryFile);
        }

        if ($resolvedEntryPath !== $resolvedSourceDir &&
            !str_starts_with($resolvedEntryPath, $resolvedSourceDir . DIRECTORY_SEPARATOR)) {
            throw new \RuntimeException('PWA manifest entry file outside the build directory: ' . $entryFile);
        }
    }

    /**
     * @param array{env: string, config: string, dest: string, releases: string, prefix: string, marker: string} $config
     */
    private function releaseArchivePath(array $config, string $version): string
    {
        return $config['releases'] . DIRECTORY_SEPARATOR . $config['prefix'] . '-' . $version . '.tar.gz';
    }

    /**
     * @param array{env: string, config: string, dest: string, releases: string, prefix: string, marker: string} $config
     */
    private function storeReleaseArchive(string $archivePath, array $config, string $version): string
    {
        File::ensureDirectoryExists($config['releases']);
        $destination = $this->releaseArchivePath($config, $version);

        if (!File::copy($archivePath, $destination)) {
            throw new \RuntimeException('Unable to store release archive: ' . $destination);
        }

        return $destination;
    }

    private function atomicReplace(string $sourceDir, string $destination): void
    {
        $parentDir = dirname($destination);
        File::ensureDirectoryExists($parentDir);

        $targetName = basename($destination);
        $this->removeStaleWorkDirs($parentDir, $targetName);

        $stagedDir = $parentDir . DIRECTORY_SEPARATOR . '.hotfix-stage-' . $targetName . '-' . bin2hex(random_bytes(4));
        $backupDir = $parentDir . DIRECTORY_SEPARATOR . '.hotfix-backup-' . $targetName . '-' . bin2hex(random_bytes(4));

        $hasDestination = is_dir($destination);

        try {
            if (!File::copyDirectory($sourceDir, $stagedDir)) {
                throw new \RuntimeException('Unable to stage hotfix files: ' . $destination);
            }

            if ($hasDestination) {
                if (!@rename($destination, $backupDir)) {
                    throw new \RuntimeException('Unable to move current destination to backup: ' . $destination);
                }
            }

            if (!@rename($stagedDir, $destination)) {
                throw new \RuntimeException('Unable to move staged hotfix into place: ' . $destination);
            }

            if (is_dir($backupDir)) {
                File::deleteDirectory($backupDir);
            }
        } catch (Throwable $e) {
            $this->recoverFromFailedReplace($destination, $backupDir);

            if (is_dir($stagedDir)) {
                File::deleteDirectory($stagedDir);
            }

            throw $e;
        }
    }

    /**
     * Puts the previous build back after a failed replace. A backup that cannot
     * be restored is left in place and reported instead of being removed.
     */
    private function recoverFromFailedReplace(string $destination, string $backupDir): void
    {
        if (!is_dir($backupDir)) {
            return;
        }

        if (is_dir($destination)) {
            File::deleteDirectory($destination);
        }

        if (!@rename($backupDir, $destination)) {
            Log::error('system:hotfix recovery failed, previous build kept in backup', [
                'destination' => $destination,
                'backup' => $backupDir,
            ]);
        }
    }

    private function removeStaleWorkDirs(string $parentDir, string $basename): void
    {
        $entries = scandir($parentDir) ?: [];
        foreach ($entries as $entry) {
            if (!str_starts_with($entry, '.hotfix-stage-' . $basename . '-') &&
                !str_starts_with($entry, '.hotfix-backup-' . $basename . '-')) {
                continue;
            }

            $path = $parentDir . DIRECTORY_SEPARATOR . $entry;
            if (!is_dir($path) || is_link($path)) {
                continue;
            }

            File::deleteDirectory($path);
        }
    }

    private function safeUrlForLog(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return '[invalid-url]';
        }

        $safe = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
        if (isset($parts['path'])) {
            $safe .= $parts['path'];
        }
        return $safe;
    }
}

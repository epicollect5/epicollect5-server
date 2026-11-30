<?php

namespace Tests\Console\Commands;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class SystemHotfixCommandTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = storage_path('framework/testing/hotfix-' . bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->tempDir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_it_rejects_invalid_target(): void
    {
        $this->artisan('system:hotfix', ['target' => 'bad'])
            ->expectsOutputToContain('Accepted targets: pwa|fb|dw')
            ->assertExitCode(1);
    }

    public function test_download_mode_requires_env_url(): void
    {
        config()->set('app.env', 'testing');
        config()->set('epicollect.setup.hotfix.pwa_url', '');

        $this->artisan('system:hotfix', ['target' => 'pwa', '--release' => '1.0.0'])
            ->expectsOutputToContain('Missing required env var HOTFIX_PWA_URL')
            ->assertExitCode(1);
    }

    public function test_dry_run_download_does_not_modify_destination(): void
    {
        $dest = $this->tempDir . '/public/pwa';
        File::ensureDirectoryExists($dest . '/assets');
        File::ensureDirectoryExists($dest . '/.vite');
        File::put($dest . '/.vite/manifest.json', $this->manifest('old'));
        File::put($dest . '/assets/old.js', 'old');

        $archivePath = $this->makeArchive('pwa', '99.0.0', $this->buildFiles('new'));

        $url = 'https://example.test/pwa-99.0.0.tar.gz';
        Http::fake([
            $url => Http::response(File::get($archivePath), 200),
        ]);
        config()->set('epicollect.setup.hotfix.pwa_url', $url);

        $this->app->usePublicPath($this->tempDir . '/public');

        $this->artisan('system:hotfix', ['target' => 'pwa', '--dry-run' => true, '--release' => '99.0.0'])
            ->expectsOutputToContain('Dry run: validation passed')
            ->assertExitCode(0);

        $this->assertSame($this->manifest('old'), File::get($dest . '/.vite/manifest.json'));
        $this->assertTrue(File::exists($dest . '/assets/old.js'));
        $this->assertFalse(File::exists($dest . '/assets/index-new.js'));
    }

    public function test_download_stores_archive_and_replaces_target(): void
    {
        $public = $this->tempDir . '/public';
        $dest = $public . '/pwa';
        File::ensureDirectoryExists($dest . '/assets');
        File::ensureDirectoryExists($dest . '/.vite');
        File::put($dest . '/.vite/manifest.json', $this->manifest('old'));
        File::put($dest . '/assets/old.js', 'old');
        File::ensureDirectoryExists($public . '/hotfix-releases/pwa');
        File::put($public . '/hotfix-releases/pwa/pwa-98.7.0.tar.gz', 'old-archive');

        $archivePath = $this->makeArchive('pwa', '99.0.0', $this->buildFiles('new'));

        $url = 'https://example.test/pwa-99.0.0.tar.gz';
        Http::fake([$url => Http::response(File::get($archivePath), 200)]);
        config()->set('epicollect.setup.hotfix.pwa_url', $url);
        $this->app->usePublicPath($public);

        $this->artisan('system:hotfix', ['target' => 'pwa', '--release' => '99.0.0'])
            ->expectsOutputToContain('Hotfix applied successfully')
            ->assertExitCode(0);

        $this->assertSame($this->manifest('new'), File::get($dest . '/.vite/manifest.json'));
        $this->assertTrue(File::exists($dest . '/assets/index-new.js'));
        $this->assertFalse(File::exists($dest . '/assets/old.js'));
        //old and new archives live in the external release store
        $this->assertSame('old-archive', File::get($public . '/hotfix-releases/pwa/pwa-98.7.0.tar.gz'));
        $this->assertTrue(File::exists($public . '/hotfix-releases/pwa/pwa-99.0.0.tar.gz'));
    }

    public function test_rollback_uses_local_release_archive(): void
    {
        $public = $this->tempDir . '/public';
        $dest = $public . '/pwa';
        File::ensureDirectoryExists($dest . '/assets');
        File::ensureDirectoryExists($dest . '/.vite');
        File::put($dest . '/.vite/manifest.json', $this->manifest('current'));
        File::put($dest . '/assets/index-current.js', 'current');

        $rollbackArchive = $this->makeArchive('pwa', '98.7.0', $this->buildFiles('rollback'));
        File::ensureDirectoryExists($public . '/hotfix-releases/pwa');
        File::copy($rollbackArchive, $public . '/hotfix-releases/pwa/pwa-98.7.0.tar.gz');

        $this->app->usePublicPath($public);

        $this->artisan('system:hotfix', ['target' => 'pwa', '--rollback' => '98.7.0'])
            ->expectsOutputToContain('Rollback applied successfully')
            ->assertExitCode(0);

        $this->assertSame($this->manifest('rollback'), File::get($dest . '/.vite/manifest.json'));
        $this->assertTrue(File::exists($dest . '/assets/index-rollback.js'));
        $this->assertTrue(File::exists($public . '/hotfix-releases/pwa/pwa-98.7.0.tar.gz'));
    }

    public function test_rollback_reports_lock_contention_instead_of_missing_archive(): void
    {
        $public = $this->tempDir . '/public';
        File::ensureDirectoryExists($public . '/hotfix-releases/pwa');
        $this->app->usePublicPath($public);

        $lock = Cache::lock(
            'system-hotfix-pwa',
            (int) config('epicollect.setup.locks.duration_system_hotfix_lock', 300)
        );
        $this->assertTrue($lock->get());

        try {
            $this->artisan('system:hotfix', ['target' => 'pwa', '--rollback' => '9.9.9'])
                ->expectsOutputToContain('already running')
                ->assertExitCode(1);
        } finally {
            $lock->release();
        }
    }

    public function test_rollback_fails_when_archive_missing(): void
    {
        $public = $this->tempDir . '/public';
        File::ensureDirectoryExists($public . '/hotfix-releases/pwa');
        $this->app->usePublicPath($public);

        $this->artisan('system:hotfix', ['target' => 'pwa', '--rollback' => '9.9.9'])
            ->expectsOutputToContain('Rollback archive not found')
            ->assertExitCode(1);
    }

    public function test_missing_marker_fails(): void
    {
        $public = $this->tempDir . '/public';
        File::ensureDirectoryExists($public . '/pwa');
        $archivePath = $this->makeArchive('pwa', '99.0.0', [
            'assets/new.js' => 'new',
        ]);
        $url = 'https://example.test/pwa-99.0.0.tar.gz';
        Http::fake([$url => Http::response(File::get($archivePath), 200)]);
        config()->set('epicollect.setup.hotfix.pwa_url', $url);
        $this->app->usePublicPath($public);

        $this->artisan('system:hotfix', ['target' => 'pwa', '--release' => '99.0.0'])
            ->expectsOutputToContain('Required marker file missing')
            ->assertExitCode(1);
    }

    public function test_manifest_entry_must_resolve_to_a_shipped_file(): void
    {
        $public = $this->tempDir . '/public';
        $dest = $public . '/pwa';
        File::ensureDirectoryExists($dest . '/.vite');
        File::put($dest . '/.vite/manifest.json', $this->manifest('old'));

        $archivePath = $this->makeArchive('pwa', '99.0.0', [
            '.vite/manifest.json' => $this->manifest('new'),
        ]);
        $url = 'https://example.test/pwa-99.0.0.tar.gz';
        Http::fake([$url => Http::response(File::get($archivePath), 200)]);
        config()->set('epicollect.setup.hotfix.pwa_url', $url);
        $this->app->usePublicPath($public);

        $this->artisan('system:hotfix', ['target' => 'pwa', '--release' => '99.0.0'])
            ->expectsOutputToContain('PWA manifest entry file missing')
            ->assertExitCode(1);

        $this->assertSame($this->manifest('old'), File::get($dest . '/.vite/manifest.json'));
    }

    public function test_manifest_entry_outside_the_build_dir_is_rejected(): void
    {
        $public = $this->tempDir . '/public';
        $dest = $public . '/pwa';
        File::ensureDirectoryExists($dest . '/.vite');
        File::put($dest . '/.vite/manifest.json', $this->manifest('old'));

        //nested build whose manifest entry points one level above the build:
        //the escape target exists in the archive, so only containment rejects it
        $manifest = json_encode([
            'index.html' => [
                'file' => '../escape.js',
                'isEntry' => true,
            ],
        ]);
        $archivePath = $this->makeArchive('pwa', '99.0.0', [
            'public/pwa/.vite/manifest.json' => $manifest,
            'public/pwa/assets/index-new.js' => 'new',
            'public/escape.js' => 'escape',
        ]);
        $url = 'https://example.test/pwa-99.0.0.tar.gz';
        Http::fake([$url => Http::response(File::get($archivePath), 200)]);
        config()->set('epicollect.setup.hotfix.pwa_url', $url);
        $this->app->usePublicPath($public);

        $this->artisan('system:hotfix', ['target' => 'pwa', '--release' => '99.0.0'])
            ->expectsOutputToContain('PWA manifest entry file outside the build directory')
            ->assertExitCode(1);

        $this->assertSame($this->manifest('old'), File::get($dest . '/.vite/manifest.json'));
    }

    public function test_unparsable_manifest_is_rejected(): void
    {
        $public = $this->tempDir . '/public';
        File::ensureDirectoryExists($public . '/pwa/.vite');

        $archivePath = $this->makeArchive('pwa', '99.0.0', [
            '.vite/manifest.json' => 'not-json',
        ]);
        $url = 'https://example.test/pwa-99.0.0.tar.gz';
        Http::fake([$url => Http::response(File::get($archivePath), 200)]);
        config()->set('epicollect.setup.hotfix.pwa_url', $url);
        $this->app->usePublicPath($public);

        $this->artisan('system:hotfix', ['target' => 'pwa', '--release' => '99.0.0'])
            ->expectsOutputToContain('PWA manifest is not valid JSON')
            ->assertExitCode(1);
    }

    public function test_concurrent_run_bails_out_without_touching_destination(): void
    {
        $public = $this->tempDir . '/public';
        $dest = $public . '/pwa';
        File::ensureDirectoryExists($dest . '/.vite');
        File::put($dest . '/.vite/manifest.json', $this->manifest('old'));

        $archivePath = $this->makeArchive('pwa', '99.0.0', $this->buildFiles('new'));
        $url = 'https://example.test/pwa-99.0.0.tar.gz';
        Http::fake([$url => Http::response(File::get($archivePath), 200)]);
        config()->set('epicollect.setup.hotfix.pwa_url', $url);
        $this->app->usePublicPath($public);

        $lock = Cache::lock(
            'system-hotfix-pwa',
            (int) config('epicollect.setup.locks.duration_system_hotfix_lock', 300)
        );
        $this->assertTrue($lock->get());

        try {
            $this->artisan('system:hotfix', ['target' => 'pwa', '--release' => '99.0.0'])
                ->expectsOutputToContain('already running')
                ->assertExitCode(1);
        } finally {
            $lock->release();
        }

        $this->assertSame($this->manifest('old'), File::get($dest . '/.vite/manifest.json'));
        $this->assertFalse(File::exists($dest . '/assets/index-new.js'));
    }

    public function test_stale_work_dirs_are_removed_before_replace(): void
    {
        $public = $this->tempDir . '/public';
        $dest = $public . '/pwa';
        File::ensureDirectoryExists($dest . '/assets');
        File::ensureDirectoryExists($dest . '/.vite');
        File::put($dest . '/.vite/manifest.json', $this->manifest('old'));

        File::ensureDirectoryExists($public . '/.hotfix-stage-pwa-crashed/assets');
        File::put($public . '/.hotfix-stage-pwa-crashed/leftover.js', 'stale');
        File::ensureDirectoryExists($public . '/.hotfix-backup-pwa-crashed/assets');
        File::put($public . '/.hotfix-backup-pwa-crashed/leftover.js', 'stale');

        $archivePath = $this->makeArchive('pwa', '99.0.0', $this->buildFiles('new'));
        $url = 'https://example.test/pwa-99.0.0.tar.gz';
        Http::fake([$url => Http::response(File::get($archivePath), 200)]);
        config()->set('epicollect.setup.hotfix.pwa_url', $url);
        $this->app->usePublicPath($public);

        $this->artisan('system:hotfix', ['target' => 'pwa', '--release' => '99.0.0'])
            ->expectsOutputToContain('Hotfix applied successfully')
            ->assertExitCode(0);

        $this->assertSame($this->manifest('new'), File::get($dest . '/.vite/manifest.json'));
        $this->assertFalse(File::exists($public . '/.hotfix-stage-pwa-crashed'));
        $this->assertFalse(File::exists($public . '/.hotfix-backup-pwa-crashed'));
        $this->assertCount(0, glob($public . '/.hotfix-stage-pwa-*') ?: []);
        $this->assertCount(0, glob($public . '/.hotfix-backup-pwa-*') ?: []);
    }

    public function test_stale_backup_is_cleaned_up_when_live_tree_is_missing(): void
    {
        $public = $this->tempDir . '/public';
        File::ensureDirectoryExists($public . '/.hotfix-backup-pwa-crashed/.vite');
        File::put($public . '/.hotfix-backup-pwa-crashed/.vite/manifest.json', $this->manifest('crashed'));

        $archivePath = $this->makeArchive('pwa', '99.0.0', $this->buildFiles('new'));
        $url = 'https://example.test/pwa-99.0.0.tar.gz';
        Http::fake([$url => Http::response(File::get($archivePath), 200)]);
        config()->set('epicollect.setup.hotfix.pwa_url', $url);
        $this->app->usePublicPath($public);

        $this->artisan('system:hotfix', ['target' => 'pwa', '--release' => '99.0.0'])
            ->assertExitCode(0);

        $this->assertSame($this->manifest('new'), File::get($public . '/pwa/.vite/manifest.json'));
        $this->assertCount(0, glob($public . '/.hotfix-backup-pwa-*') ?: []);
    }

    public function test_nested_build_under_public_pwa_is_selected_over_root_assets(): void
    {
        $public = $this->tempDir . '/public';

        $archivePath = $this->makeArchive('pwa', '99.0.0', [
            'assets/other.js' => 'root-noise',
            'public/pwa/.vite/manifest.json' => $this->manifest('nested'),
            'public/pwa/assets/index-nested.js' => 'nested',
        ]);
        $url = 'https://example.test/pwa-99.0.0.tar.gz';
        Http::fake([$url => Http::response(File::get($archivePath), 200)]);
        config()->set('epicollect.setup.hotfix.pwa_url', $url);
        $this->app->usePublicPath($public);

        $this->artisan('system:hotfix', ['target' => 'pwa', '--release' => '99.0.0'])
            ->expectsOutputToContain('Hotfix applied successfully')
            ->assertExitCode(0);

        $this->assertSame($this->manifest('nested'), File::get($public . '/pwa/.vite/manifest.json'));
        $this->assertTrue(File::exists($public . '/pwa/assets/index-nested.js'));
        $this->assertFalse(File::exists($public . '/pwa/assets/other.js'));
    }

    public function test_failed_staging_keeps_the_previous_build(): void
    {
        $public = $this->tempDir . '/public';
        $dest = $public . '/pwa';
        File::ensureDirectoryExists($dest . '/.vite');
        File::put($dest . '/.vite/manifest.json', $this->manifest('old'));

        $archivePath = $this->makeArchive('pwa', '99.0.0', $this->buildFiles('new'));
        $url = 'https://example.test/pwa-99.0.0.tar.gz';
        Http::fake([$url => Http::response(File::get($archivePath), 200)]);
        config()->set('epicollect.setup.hotfix.pwa_url', $url);
        $this->app->usePublicPath($public);

        //staging fails right before the swap: the live tree must stay intact
        $fs = Mockery::mock(Filesystem::class . '[copyDirectory]');
        $fs->shouldReceive('copyDirectory')->once()->andReturn(false);
        File::swap($fs);

        $this->artisan('system:hotfix', ['target' => 'pwa', '--release' => '99.0.0'])
            ->expectsOutputToContain('Unable to stage hotfix files')
            ->assertExitCode(1);

        $this->assertSame($this->manifest('old'), File::get($dest . '/.vite/manifest.json'));
        $this->assertFalse(File::exists($dest . '/assets/index-new.js'));
        $this->assertCount(0, glob($public . '/.hotfix-stage-pwa-*') ?: []);
        $this->assertCount(0, glob($public . '/.hotfix-backup-pwa-*') ?: []);
    }

    /**
     * Minimal valid PWA build: manifest with an index.html entry plus the file
     * it points at, which the command now validates before publishing.
     *
     * @return array<string, string>
     */
    private function buildFiles(string $tag): array
    {
        return [
            '.vite/manifest.json' => $this->manifest($tag),
            'assets/index-' . $tag . '.js' => $tag,
        ];
    }

    private function manifest(string $tag): string
    {
        return json_encode([
            'index.html' => [
                'file' => 'assets/index-' . $tag . '.js',
                'isEntry' => true,
            ],
        ]);
    }


    /**
     * @param array<string, string> $files
     */
    private function makeArchive(string $prefix, string $version, array $files): string
    {
        $root = $this->tempDir . '/build-' . $prefix . '-' . $version . '-' . bin2hex(random_bytes(3));
        File::ensureDirectoryExists($root);
        foreach ($files as $path => $content) {
            $full = $root . '/' . $path;
            File::ensureDirectoryExists(dirname($full));
            File::put($full, $content);
        }

        $tarPath = $this->tempDir . '/' . $prefix . '-' . $version . '.tar';
        $gzPath = $tarPath . '.gz';

        $phar = new \PharData($tarPath);
        $phar->buildFromDirectory($root);

        $gz = gzopen($gzPath, 'wb9');
        $in = fopen($tarPath, 'rb');
        while (!feof($in)) {
            gzwrite($gz, fread($in, 1024 * 1024));
        }
        fclose($in);
        gzclose($gz);
        @unlink($tarPath);

        return $gzPath;
    }
}

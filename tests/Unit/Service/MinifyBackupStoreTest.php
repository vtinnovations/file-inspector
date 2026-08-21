<?php

/*
 * File Inspector
 *
 * Package: vtinnovations/file-inspector
 * Copyright: V&T Innovations Team
 * Licence: LGPL-3.0-or-later
 * Website: https://www.v-t.one
 */

declare(strict_types=1);

namespace Vtinnovations\FileInspector\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Vtinnovations\FileInspector\Service\MinifyBackupStore;

final class MinifyBackupStoreTest extends TestCase
{
    private string $projectDir;
    private MinifyBackupStore $store;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'fi-minify-backup-' . bin2hex(random_bytes(6));
        @mkdir($this->projectDir, 0775, true);
        $this->store = new MinifyBackupStore($this->projectDir);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->projectDir);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $path = $dir . \DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }

        @rmdir($dir);
    }

    private function createFile(string $relativePath, string $content): string
    {
        $abs = $this->projectDir . \DIRECTORY_SEPARATOR . str_replace('/', \DIRECTORY_SEPARATOR, $relativePath);
        @mkdir(\dirname($abs), 0775, true);
        file_put_contents($abs, $content);

        return $abs;
    }

    private function backupRoot(): string
    {
        return $this->projectDir . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fi_minify_backups';
    }

    public function testBackupCopiesBytesAndAppendsManifestLine(): void
    {
        $content = '.a { color: red; }';
        $abs     = $this->createFile('files/app.css', $content);

        $token = $this->store->backup('batch1', 'files/app.css', $abs);

        $batchDir = $this->backupRoot() . \DIRECTORY_SEPARATOR . 'batch1';
        self::assertFileExists($batchDir . \DIRECTORY_SEPARATOR . $token);
        self::assertSame($content, file_get_contents($batchDir . \DIRECTORY_SEPARATOR . $token));

        // Original file must still exist untouched — backup() copies, it never moves.
        self::assertFileExists($abs);

        $manifestLines = array_filter(explode("\n", (string) file_get_contents($batchDir . '/manifest.jsonl')));
        self::assertCount(1, $manifestLines);

        $entry = json_decode(reset($manifestLines), true);
        self::assertSame($token, $entry['token']);
        self::assertSame('files/app.css', $entry['path']);
        self::assertSame(\strlen($content), $entry['size']);
    }

    public function testPurgeOldBatchesKeepsOnlyTheNewestBatches(): void
    {
        $abs = $this->createFile('files/app.css', '.a{}');

        for ($i = 0; $i < 5; ++$i) {
            $this->store->backup('batch' . $i, 'files/app.css', $abs);
            // Force distinct mtimes so ordering is deterministic regardless of filesystem timestamp resolution.
            touch($this->backupRoot() . '/batch' . $i, time() + $i);
        }

        $this->store->purgeOldBatches(2);

        $remaining = glob($this->backupRoot() . '/*', \GLOB_ONLYDIR) ?: [];
        $remainingNames = array_map('basename', $remaining);

        self::assertCount(2, $remaining);
        self::assertContains('batch3', $remainingNames);
        self::assertContains('batch4', $remainingNames);
    }

    public function testPurgeOldBatchesDoesNothingWhenUnderTheCap(): void
    {
        $abs = $this->createFile('files/app.css', '.a{}');
        $this->store->backup('batch0', 'files/app.css', $abs);

        $this->store->purgeOldBatches(20);

        self::assertCount(1, glob($this->backupRoot() . '/*', \GLOB_ONLYDIR) ?: []);
    }
}

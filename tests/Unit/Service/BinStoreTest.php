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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Vtinnovations\FileInspector\Service\BinStore;
use Vtinnovations\FileInspector\Service\DbafsGateway;

final class BinStoreTest extends TestCase
{
    private Connection $connection;
    private DbafsGateway $gateway;
    private BinStore $bin;
    private string $projectDir;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $this->connection->executeStatement(
            'CREATE TABLE tl_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                pid BLOB, uuid BLOB, type TEXT, path TEXT, name TEXT,
                extension TEXT, hash TEXT, tstamp INTEGER, meta BLOB
            )'
        );

        $this->connection->executeStatement(
            "CREATE TABLE tl_fi_bin (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tstamp INTEGER NOT NULL DEFAULT 0,
                deleted_at INTEGER NOT NULL DEFAULT 0,
                restored_at INTEGER NOT NULL DEFAULT 0,
                operator TEXT NOT NULL DEFAULT '',
                batch TEXT NOT NULL DEFAULT '',
                scan_id INTEGER NOT NULL DEFAULT 0,
                path TEXT NOT NULL DEFAULT '',
                name TEXT NOT NULL DEFAULT '',
                extension TEXT NOT NULL DEFAULT '',
                size INTEGER NOT NULL DEFAULT 0,
                hash TEXT NOT NULL DEFAULT '',
                uuid TEXT NOT NULL DEFAULT '',
                file_row TEXT,
                bin_path TEXT NOT NULL DEFAULT '',
                status TEXT NOT NULL DEFAULT 'pending',
                original_status TEXT NOT NULL DEFAULT ''
            )"
        );

        $this->projectDir = sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'fi-bin-' . bin2hex(random_bytes(6));
        @mkdir($this->projectDir . \DIRECTORY_SEPARATOR . 'files', 0775, true);

        $this->gateway = new DbafsGateway($this->connection);
        $this->bin     = new BinStore($this->connection, $this->gateway, $this->projectDir, 'files');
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

    private function abs(string $rel): string
    {
        return $this->projectDir . \DIRECTORY_SEPARATOR . str_replace('/', \DIRECTORY_SEPARATOR, $rel);
    }

    private function createFile(string $rel, string $content): string
    {
        $abs = $this->abs($rel);
        @mkdir(\dirname($abs), 0775, true);
        file_put_contents($abs, $content);

        return $abs;
    }

    /** @return string uuid bytes */
    private function seedFileRow(string $rel): string
    {
        $uuid = "\x20\x00\xab\x00" . random_bytes(12);

        $this->connection->insert('tl_files', [
            'uuid'      => $uuid,
            'type'      => 'file',
            'path'      => $rel,
            'name'      => basename($rel),
            'extension' => pathinfo($rel, \PATHINFO_EXTENSION),
            'hash'      => 'cafebabe',
            'tstamp'    => 1_700_000_000,
        ], ['uuid' => ParameterType::BINARY]);

        return $uuid;
    }

    /**
     * Full deletion into the bin, as CleanupService does it: create the file and
     * its DBAFS row, enqueue into the bin, then purge the DBAFS row.
     *
     * @return array{0: int, 1: string} [bin id, uuid bytes]
     */
    private function deleteToBin(string $rel, string $content): array
    {
        $absPath = $this->createFile($rel, $content);
        $uuid    = $this->seedFileRow($rel);
        $snap    = $this->gateway->snapshot($rel);

        $id = $this->bin->enqueue($snap ?? [], $absPath, $rel, \strlen($content), 'batch1', 'tester', 0, 'NO_REFERENCES_FOUND');
        $this->gateway->purge($rel);

        return [$id, $uuid];
    }

    private function binFiles(): array
    {
        return glob($this->projectDir . \DIRECTORY_SEPARATOR . 'var' . \DIRECTORY_SEPARATOR . 'fi_bin' . \DIRECTORY_SEPARATOR . '*') ?: [];
    }

    public function testEnqueueMovesBytesIntoTheBinAndRecordsARow(): void
    {
        [$id] = $this->deleteToBin('files/sub/a.jpg', 'AAA');

        self::assertGreaterThan(0, $id);
        self::assertFileDoesNotExist($this->abs('files/sub/a.jpg'));
        self::assertSame(1, $this->bin->count());
        self::assertCount(1, $this->binFiles());

        $entries = $this->bin->list();
        self::assertCount(1, $entries);
        self::assertSame('files/sub/a.jpg', $entries[0]->path);
        self::assertSame(3, $entries[0]->size);
        self::assertTrue($entries[0]->bytesPresent);
    }

    public function testRestoreReturnsTheFileAndReinstatesTheRecordWithTheSameUuid(): void
    {
        [$id, $uuid] = $this->deleteToBin('files/sub/a.jpg', 'AAA');

        $result = $this->bin->restore([$id]);

        self::assertSame(1, $result->restoredCount);
        self::assertSame(0, $result->failedCount);
        self::assertFileExists($this->abs('files/sub/a.jpg'));
        self::assertStringEqualsFile($this->abs('files/sub/a.jpg'), 'AAA');

        self::assertTrue($this->gateway->pathExists('files/sub/a.jpg'));
        $stored = $this->connection->fetchOne("SELECT uuid FROM tl_files WHERE path = 'files/sub/a.jpg'");
        self::assertSame($uuid, $stored);

        // No longer pending, and the archived bytes are gone.
        self::assertSame(0, $this->bin->count());
        self::assertCount(0, $this->binFiles());
    }

    public function testDetectConflictsFindsAFileOccupyingTheOriginalPath(): void
    {
        [$id] = $this->deleteToBin('files/a.jpg', 'AAA');
        $this->createFile('files/a.jpg', 'NEW'); // re-uploaded in the meantime

        $conflicts = $this->bin->detectConflicts([$id]);

        self::assertCount(1, $conflicts);
        self::assertSame($id, $conflicts[0]->id);
    }

    public function testRestoreSkipLeavesTheExistingFileAndKeepsTheEntry(): void
    {
        [$id] = $this->deleteToBin('files/a.jpg', 'AAA');
        $this->createFile('files/a.jpg', 'NEW');

        $result = $this->bin->restore([$id], [$id => 'skip']);

        self::assertSame(0, $result->restoredCount);
        self::assertSame(1, $result->skippedCount);
        self::assertStringEqualsFile($this->abs('files/a.jpg'), 'NEW');
        self::assertSame(1, $this->bin->count()); // still recoverable
    }

    public function testRestoreReplaceOverwritesAndReinstatesTheUuid(): void
    {
        [$id, $uuid] = $this->deleteToBin('files/a.jpg', 'AAA');
        $this->createFile('files/a.jpg', 'NEW');

        $result = $this->bin->restore([$id], [$id => 'replace'], 'tester');

        self::assertSame(1, $result->restoredCount);
        self::assertStringEqualsFile($this->abs('files/a.jpg'), 'AAA');
        self::assertTrue($this->gateway->uuidExists(bin2hex($uuid)));

        // The file that was replaced is not gone: it waits in the bin.
        $entries = $this->bin->list();
        self::assertCount(1, $entries);
        self::assertSame('files/a.jpg', $entries[0]->path);
        self::assertSame(BinStore::STATUS_REPLACED, $entries[0]->originalStatus);
        self::assertSame('tester', $entries[0]->operator);
        self::assertTrue($entries[0]->bytesPresent);
    }

    public function testAFileDisplacedByReplaceCanItselfBeRestored(): void
    {
        [$id] = $this->deleteToBin('files/a.jpg', 'AAA');
        $this->createFile('files/a.jpg', 'NEW');
        $this->bin->restore([$id], [$id => 'replace']);

        $displaced = $this->bin->list()[0];
        $result    = $this->bin->restore([$displaced->id], [$displaced->id => 'replace']);

        self::assertSame(1, $result->restoredCount);
        self::assertStringEqualsFile($this->abs('files/a.jpg'), 'NEW');
        self::assertSame(1, $this->bin->count()); // and now "AAA" waits in the bin
    }

    public function testPurgeRemovesBytesAndRow(): void
    {
        [$id] = $this->deleteToBin('files/a.jpg', 'AAA');

        $removed = $this->bin->purge([$id]);

        self::assertSame(1, $removed);
        self::assertSame(0, $this->bin->count());
        self::assertCount(0, $this->binFiles());
    }

    public function testEmptyBinRemovesEveryEntry(): void
    {
        $this->deleteToBin('files/a.jpg', 'AAA');
        $this->deleteToBin('files/b.jpg', 'BBBB');
        self::assertSame(2, $this->bin->count());

        $removed = $this->bin->emptyBin();

        self::assertSame(2, $removed);
        self::assertSame(0, $this->bin->count());
        self::assertCount(0, $this->binFiles());
    }

    public function testAFileWithoutADbafsRowRestoresItsBytesOnly(): void
    {
        // No tl_files row for this one — only bytes exist.
        $absPath = $this->createFile('files/orphan.txt', 'ORPHAN');
        $id      = $this->bin->enqueue([], $absPath, 'files/orphan.txt', 6, 'batch', 'tester', 0, 'NO_REFERENCES_FOUND');

        $result = $this->bin->restore([$id]);

        self::assertSame(1, $result->restoredCount);
        self::assertStringEqualsFile($this->abs('files/orphan.txt'), 'ORPHAN');
        self::assertFalse($this->gateway->pathExists('files/orphan.txt'));
    }
}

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
use Vtinnovations\FileInspector\Service\DbafsGateway;

final class DbafsGatewayTest extends TestCase
{
    private Connection $connection;
    private DbafsGateway $gateway;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        // Mirror the shape of Contao's tl_files: uuid/pid are binary (BLOB here so the
        // gateway's schema introspection classifies them as binary columns).
        //
        // meta is the one deliberate divergence. Contao declares it "blob NULL", which the gateway
        // would therefore hex-encode like any other binary column; it is TEXT here so this test can
        // assert that a non-binary column survives a snapshot untouched. What a real blob meta does
        // on the round trip is covered by uuid and pid.
        $this->connection->executeStatement(
            'CREATE TABLE tl_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                pid BLOB,
                uuid BLOB,
                type TEXT,
                path TEXT,
                name TEXT,
                extension TEXT,
                hash TEXT,
                tstamp INTEGER,
                meta TEXT,
                importantPartX REAL
            )'
        );

        $this->gateway = new DbafsGateway($this->connection);
    }

    /** Insert a file row and return [uuid bytes, pid bytes]. */
    private function seedFile(string $path = 'files/a.jpg'): array
    {
        // Deliberately embed a null byte so the test proves binary binding is used.
        $uuid = "\x10\x00\x9f\x00" . random_bytes(12);
        $pid  = "\x00\x01\x02\x03" . random_bytes(12);

        $this->connection->insert('tl_files', [
            'pid'            => $pid,
            'uuid'           => $uuid,
            'type'           => 'file',
            'path'           => $path,
            'name'           => basename($path),
            'extension'      => pathinfo($path, \PATHINFO_EXTENSION),
            'hash'           => 'deadbeef',
            'tstamp'         => 1_700_000_000,
            'meta'           => 'a:1:{s:2:"en";a:1:{s:5:"title";s:3:"Hey";}}',
            'importantPartX' => 0.25,
        ], [
            'pid'  => ParameterType::BINARY,
            'uuid' => ParameterType::BINARY,
        ]);

        return [$uuid, $pid];
    }

    public function testSnapshotHexEncodesBinaryColumnsAndKeepsTheRest(): void
    {
        [$uuid, $pid] = $this->seedFile();

        $snap = $this->gateway->snapshot('files/a.jpg');

        self::assertNotNull($snap);
        self::assertSame(bin2hex($uuid), $snap['uuid']);
        self::assertSame(bin2hex($pid), $snap['pid']);
        self::assertSame('files/a.jpg', $snap['path']);
        self::assertSame('deadbeef', $snap['hash']);
        self::assertSame('a:1:{s:2:"en";a:1:{s:5:"title";s:3:"Hey";}}', $snap['meta']);
    }

    public function testSnapshotReturnsNullForAnUnknownPath(): void
    {
        self::assertNull($this->gateway->snapshot('files/missing.jpg'));
    }

    public function testReinsertRestoresTheRowWithTheOriginalBinaryUuidVerbatim(): void
    {
        [$uuid] = $this->seedFile();
        $snap   = $this->gateway->snapshot('files/a.jpg');

        // Simulate deletion.
        $this->gateway->purge('files/a.jpg');
        self::assertFalse($this->gateway->pathExists('files/a.jpg'));
        self::assertFalse($this->gateway->uuidExists(bin2hex($uuid)));

        $this->gateway->reinsert($snap, false);

        self::assertTrue($this->gateway->pathExists('files/a.jpg'));
        self::assertTrue($this->gateway->uuidExists(bin2hex($uuid)));

        // The binary uuid must survive the round-trip byte-for-byte.
        $stored = $this->connection->fetchOne("SELECT uuid FROM tl_files WHERE path = 'files/a.jpg'");
        self::assertSame($uuid, $stored);

        $meta = $this->connection->fetchOne("SELECT meta FROM tl_files WHERE path = 'files/a.jpg'");
        self::assertSame('a:1:{s:2:"en";a:1:{s:5:"title";s:3:"Hey";}}', $meta);

        // camelCase columns (Contao's importantPartX/Y/…) must not be dropped by the
        // lowercased-schema-key mismatch — the image focal point has to survive.
        $part = $this->connection->fetchOne("SELECT importantPartX FROM tl_files WHERE path = 'files/a.jpg'");
        self::assertSame(0.25, (float) $part);
    }

    public function testReinsertNeverReusesTheOriginalPrimaryKey(): void
    {
        $this->seedFile();
        $originalId = (int) $this->connection->fetchOne("SELECT id FROM tl_files WHERE path = 'files/a.jpg'");
        $snap       = $this->gateway->snapshot('files/a.jpg');

        $this->gateway->purge('files/a.jpg');
        $this->gateway->reinsert($snap, false);

        $newId = (int) $this->connection->fetchOne("SELECT id FROM tl_files WHERE path = 'files/a.jpg'");
        self::assertNotSame($originalId, $newId);
    }

    public function testReinsertWithReplaceRemovesAConflictingRowAtTheSamePath(): void
    {
        [$uuid] = $this->seedFile();
        $snap   = $this->gateway->snapshot('files/a.jpg');
        $this->gateway->purge('files/a.jpg');

        // Something else now occupies the path with a different uuid.
        $this->connection->insert('tl_files', [
            'uuid' => random_bytes(16),
            'type' => 'file',
            'path' => 'files/a.jpg',
            'name' => 'a.jpg',
        ], ['uuid' => ParameterType::BINARY]);

        $this->gateway->reinsert($snap, true);

        // Exactly one row remains, carrying the original uuid.
        $count = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM tl_files WHERE path = 'files/a.jpg'");
        self::assertSame(1, $count);
        self::assertTrue($this->gateway->uuidExists(bin2hex($uuid)));
    }
}

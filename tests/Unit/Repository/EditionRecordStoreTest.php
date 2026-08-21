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

namespace Vtinnovations\FileInspector\Tests\Unit\Repository;

use PHPUnit\Framework\TestCase;
use Vtinnovations\FileInspector\Repository\EditionRecordStore;

/**
 * Record and seal are one transaction: either both are activated, or the previous pair survives.
 */
final class EditionRecordStoreTest extends TestCase
{
    private string $projectDir;
    private EditionRecordStore $store;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/fi-store-' . bin2hex(random_bytes(6));
        $this->store      = new EditionRecordStore($this->projectDir);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->projectDir);
    }

    public function testBytesAreStoredVerbatimTogetherWithTheirSeal(): void
    {
        $bytes = '{"license_version":7,"note":"exact  bytes\twith whitespace"}';
        $seal  = ['license_version' => 7, 'license_md5' => md5($bytes)];

        self::assertTrue($this->store->replace($bytes, $seal, static fn (): bool => true));
        self::assertSame($bytes, $this->store->readRecord());
        self::assertSame($seal, $this->store->readSeal());
    }

    public function testAStagedCandidateThatFailsVerificationNeverBecomesActive(): void
    {
        $this->store->replace('{"license_version":7}', ['v' => 7], static fn (): bool => true);

        self::assertFalse($this->store->replace('{"license_version":9}', ['v' => 9], static fn (): bool => false));
        self::assertSame('{"license_version":7}', $this->store->readRecord());
        self::assertSame(['v' => 7], $this->store->readSeal());
    }

    public function testAPairThatFailsAfterActivationIsRolledBack(): void
    {
        $this->store->replace('{"license_version":7}', ['v' => 7], static fn (): bool => true);

        // Accepts the staged copy, refuses the activated one: the store must restore the old pair.
        $calls = 0;
        $verify = static function () use (&$calls): bool {
            ++$calls;

            return 1 === $calls;
        };

        self::assertFalse($this->store->replace('{"license_version":9}', ['v' => 9], $verify));
        self::assertSame('{"license_version":7}', $this->store->readRecord());
        self::assertSame(['v' => 7], $this->store->readSeal());
    }

    public function testNoTemporaryOrBackupFilesSurviveASuccessfulActivation(): void
    {
        $this->store->replace('{"license_version":7}', ['v' => 7], static fn (): bool => true);
        $this->store->replace('{"license_version":9}', ['v' => 9], static fn (): bool => true);

        $left = array_values(array_diff(
            scandir($this->projectDir . '/var/file_inspector/state') ?: [],
            ['.', '..'],
        ));
        sort($left);

        self::assertSame(['.lock', 'record.json', 'seal.json'], $left);
    }

    public function testThePreRelocationRecordIsAdoptedOnceAndThenRemoved(): void
    {
        $legacyDir = $this->projectDir . '/var/file_inspector';
        mkdir($legacyDir, 0750, true);
        file_put_contents($legacyDir . '/license.json', '{"license_version":4}');

        self::assertSame('{"license_version":4}', $this->store->readRecord());
        self::assertFileDoesNotExist($legacyDir . '/license.json');
        self::assertSame('{"license_version":4}', $this->store->readRecord());
        self::assertNull($this->store->readSeal(), 'The pre-relocation store carried no seal.');
    }

    public function testClearRemovesEverythingIncludingRemnants(): void
    {
        $this->store->replace('{"license_version":7}', ['v' => 7], static fn (): bool => true);
        $this->store->clear();

        self::assertNull($this->store->readRecord());
        self::assertNull($this->store->readSeal());
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }

        @rmdir($dir);
    }
}

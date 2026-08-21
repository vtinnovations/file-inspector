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
use Vtinnovations\FileInspector\Service\MinifiedFileRegistry;

final class MinifiedFileRegistryTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'fi-minified-registry-' . bin2hex(random_bytes(6));
        @mkdir($this->projectDir, 0775, true);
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

    public function testUnknownPathIsNotKnownMinified(): void
    {
        $registry = new MinifiedFileRegistry($this->projectDir);

        self::assertFalse($registry->isKnownMinified('files/app.css', 123));
    }

    public function testMarkedPathIsKnownMinifiedAtTheRecordedSize(): void
    {
        $registry = new MinifiedFileRegistry($this->projectDir);

        $registry->markMinified('files/app.css', 42);

        self::assertTrue($registry->isKnownMinified('files/app.css', 42));
        self::assertFalse($registry->isKnownMinified('files/app.css', 99));
    }

    public function testTheMarkSurvivesAFreshInstanceBackedByTheSameProjectDir(): void
    {
        (new MinifiedFileRegistry($this->projectDir))->markMinified('files/app.css', 42);

        $reloaded = new MinifiedFileRegistry($this->projectDir);

        self::assertTrue($reloaded->isKnownMinified('files/app.css', 42));
    }

    public function testMarkingASecondPathDoesNotDisturbTheFirst(): void
    {
        $registry = new MinifiedFileRegistry($this->projectDir);

        $registry->markMinified('files/app.css', 42);
        $registry->markMinified('files/script.js', 10);

        self::assertTrue($registry->isKnownMinified('files/app.css', 42));
        self::assertTrue($registry->isKnownMinified('files/script.js', 10));
    }
}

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
use Vtinnovations\FileInspector\Service\SettingsStore;

final class SettingsStoreTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'fi-settings-store-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir . '/var', 0775, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->projectDir . '/var/fi_settings.json');
        @rmdir($this->projectDir . '/var');
        @rmdir($this->projectDir);
    }

    public function testNoSettingsFileIsNotCustom(): void
    {
        self::assertFalse((new SettingsStore($this->projectDir))->hasCustomSettings());
    }

    public function testSettingsSavedBackToTheDefaultsAreNotCustom(): void
    {
        $store = new SettingsStore($this->projectDir);
        $store->save([
            'ignoredFolders'    => array_reverse(array_map('strtoupper', SettingsStore::DEFAULT_FOLDERS)),
            'ignoredExtensions' => SettingsStore::DEFAULT_EXTENSIONS,
        ]);

        self::assertFalse($store->hasCustomSettings());
    }

    public function testAnAddedRuleIsCustom(): void
    {
        $store = new SettingsStore($this->projectDir);
        $store->save([
            'ignoredFolders'    => [...SettingsStore::DEFAULT_FOLDERS, 'drafts'],
            'ignoredExtensions' => SettingsStore::DEFAULT_EXTENSIONS,
        ]);

        self::assertTrue($store->hasCustomSettings());
    }

    public function testARemovedDefaultIsCustom(): void
    {
        $store = new SettingsStore($this->projectDir);
        $store->save([
            'ignoredFolders'    => SettingsStore::DEFAULT_FOLDERS,
            'ignoredExtensions' => ['php', 'phar'],
        ]);

        self::assertTrue($store->hasCustomSettings());
    }
}

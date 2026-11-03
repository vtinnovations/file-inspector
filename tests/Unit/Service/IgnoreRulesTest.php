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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vtinnovations\FileInspector\Service\IgnoreRules;
use Vtinnovations\FileInspector\Service\SettingsStore;

final class IgnoreRulesTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'fi-ignore-rules-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir . '/var', 0775, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->projectDir . '/var/fi_settings.json');
        @rmdir($this->projectDir . '/var');
        @rmdir($this->projectDir);
    }

    /** @return iterable<string, array{list<string>, list<string>, string, bool}> */
    public static function cases(): iterable
    {
        yield 'top-level folder'          => [['archive'], [], 'files/archive/a.jpg', true];
        yield 'nested folder'             => [['archive'], [], 'files/2024/archive/a.jpg', true];
        yield 'folder, other case'        => [['archive'], [], 'files/Archive/a.jpg', true];
        yield 'similar folder name'       => [['archive'], [], 'files/archived/a.jpg', false];
        yield 'file named like the rule'  => [['archive'], [], 'files/img/archive', false];
        yield 'folder with a space'       => [['old stuff'], [], 'files/a/Old Stuff/b.png', true];
        yield 'umlaut folder, other case' => [['Ältere Bilder'], [], 'files/ältere bilder/x.jpg', true];
        yield 'nested path rule'          => [['Bilder/Archiv'], [], 'files/bilder/archiv/x.jpg', true];
        yield 'path rule is rooted'       => [['Bilder/Archiv'], [], 'files/x/Bilder/Archiv/y.jpg', false];
        yield 'files/ prefix typed'       => [['files/archive/'], [], 'files/archive/a.jpg', true];
        yield 'glob per segment'          => [['backup-*'], [], 'files/a/Backup-2023/x.zip', true];
        yield 'literal brackets'          => [['Bilder [alt]'], [], 'files/Bilder [alt]/x.jpg', true];
        yield 'extension'                 => [[], ['php'], 'files/a/x.PHP', true];
        yield 'leading dot typed'         => [[], ['.Php'], 'files/a/x.php', true];
        yield 'double extension'          => [[], ['tar.gz'], 'files/a/backup.tar.gz', true];
        yield 'double ext, single part'   => [[], ['tar.gz'], 'files/a/backup.gz', false];
        yield 'extension is not the name' => [[], ['php'], 'files/a/php', false];
        yield 'extension glob'            => [[], ['ph*'], 'files/a/x.phtml', true];
        yield 'unrelated file'            => [['archive'], ['php'], 'files/img/logo.png', false];
    }

    /**
     * @param list<string> $folders
     * @param list<string> $extensions
     */
    #[DataProvider('cases')]
    public function testShouldIgnore(array $folders, array $extensions, string $path, bool $expected): void
    {
        (new SettingsStore($this->projectDir))->save(['ignoredFolders' => $folders, 'ignoredExtensions' => $extensions]);
        $rules = new IgnoreRules('files', new SettingsStore($this->projectDir));

        self::assertSame($expected, $rules->shouldIgnore($path));
    }

    public function testFolderRulesAreNormalisedAndValidated(): void
    {
        self::assertSame('archive', IgnoreRules::normaliseFolderRule(' /files/archive/ ', 'files'));
        self::assertSame('Bilder/Archiv', IgnoreRules::normaliseFolderRule('Bilder\\\\Archiv//', 'files'));
        self::assertSame('filesystem', IgnoreRules::normaliseFolderRule('filesystem', 'files'));
        self::assertNull(IgnoreRules::folderRuleError('Ältere Bilder (2019)'));
        self::assertSame('traversal', IgnoreRules::folderRuleError('a/../b'));
        self::assertSame('invalid_char', IgnoreRules::folderRuleError("a\0b"));
        self::assertSame('too_long', IgnoreRules::folderRuleError(str_repeat('a', IgnoreRules::MAX_FOLDER_LENGTH + 1)));
    }

    public function testExtensionRulesAreNormalisedAndValidated(): void
    {
        self::assertSame('php', IgnoreRules::normaliseExtensionRule('..PHP '));
        self::assertNull(IgnoreRules::extensionRuleError('tar.gz'));
        self::assertNotNull(IgnoreRules::extensionRuleError('tar..gz'));
        self::assertNotNull(IgnoreRules::extensionRuleError('a/b'));
    }
}

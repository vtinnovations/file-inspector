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

use Contao\CoreBundle\Framework\ContaoFramework;
use PHPUnit\Framework\TestCase;
use Vtinnovations\FileInspector\Service\EntitlementDeniedException;
use Vtinnovations\FileInspector\Service\IgnoreRules;
use Vtinnovations\FileInspector\Service\MinifiedFileRegistry;
use Vtinnovations\FileInspector\Service\MinifyBackupStore;
use Vtinnovations\FileInspector\Service\MinifyLogger;
use Vtinnovations\FileInspector\Service\MinifyService;
use Vtinnovations\FileInspector\Scanner\FileSystemScanner;
use Vtinnovations\FileInspector\Service\SettingsStore;
use Vtinnovations\FileInspector\Tests\Support\BuildsEditionStack;
use Vtinnovations\FileInspector\Tests\Support\EditionStack;

final class MinifyServiceTest extends TestCase
{
    use BuildsEditionStack;

    private string $projectDir;
    private ?EditionStack $stack = null;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'fi-minify-' . bin2hex(random_bytes(6));
        @mkdir($this->projectDir . \DIRECTORY_SEPARATOR . 'files', 0775, true);
    }

    protected function tearDown(): void
    {
        $this->stack?->cleanUp();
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

    private function createFile(string $relativePath, string $content): void
    {
        $abs = $this->projectDir . \DIRECTORY_SEPARATOR . str_replace('/', \DIRECTORY_SEPARATOR, $relativePath);
        @mkdir(\dirname($abs), 0775, true);
        file_put_contents($abs, $content);
    }

    /** A framework double that never has a real Contao kernel behind it: getAdapter() always fails, exercising MinifyService's best-effort catch. */
    private function framework(): ContaoFramework
    {
        $framework = $this->createMock(ContaoFramework::class);
        $framework->method('getAdapter')->willThrowException(new \RuntimeException('no Contao kernel in this unit test'));

        return $framework;
    }

    /** Real EntitlementPolicy over a real (temp-dir) edition stack, seeded to a paid record. */
    private function paidPolicy(): EditionStack
    {
        $stack = $this->buildStack();
        $bytes = $stack->factory->record(); // default payload is already license_package = 'pro'
        $seal  = $stack->factory->seal($bytes);

        self::assertTrue($stack->store->replace($bytes, $seal, static fn (): bool => true));

        $this->stack = $stack;

        return $stack;
    }

    /** Real EntitlementPolicy over a fresh edition stack with no record ever stored — unlicensed. */
    private function unlicensedPolicy(): EditionStack
    {
        $stack       = $this->buildStack();
        $this->stack = $stack;

        return $stack;
    }

    private function scanner(): FileSystemScanner
    {
        $settings = new SettingsStore($this->projectDir);
        $ignore   = new IgnoreRules('files', $settings);

        return new FileSystemScanner($this->projectDir, 'files', $ignore);
    }

    private function service(EditionStack $stack): MinifyService
    {
        return new MinifyService(
            $this->framework(),
            $stack->policy,
            $this->scanner(),
            new MinifyBackupStore($this->projectDir),
            new MinifyLogger($this->projectDir),
            new MinifiedFileRegistry($this->projectDir),
            $this->projectDir,
            'files',
        );
    }

    public function testListFilesFiltersToCssAndJsAndFlagsAlreadyMinified(): void
    {
        $this->createFile('files/app.css', '.a { color: red; }');
        $this->createFile('files/app.min.css', '.a{color:red}');
        $this->createFile('files/script.js', 'var a = 1;');
        $this->createFile('files/photo.jpg', 'not-really-a-jpg');

        $service = $this->service($this->unlicensedPolicy());
        $files   = $service->listFiles();

        self::assertCount(3, $files);

        $byPath = [];
        foreach ($files as $file) {
            $byPath[$file->relativePath] = $file;
        }

        self::assertArrayHasKey('files/app.css', $byPath);
        self::assertArrayHasKey('files/app.min.css', $byPath);
        self::assertArrayHasKey('files/script.js', $byPath);
        self::assertArrayNotHasKey('files/photo.jpg', $byPath);

        self::assertSame('css', $byPath['files/app.css']->extension);
        self::assertFalse($byPath['files/app.css']->looksMinified);
        self::assertTrue($byPath['files/app.min.css']->looksMinified);
        self::assertSame('js', $byPath['files/script.js']->extension);
    }

    public function testBuildSelectionRejectsNonCssJsAndOutOfUploadDirPaths(): void
    {
        $this->createFile('files/app.css', '.a { color: red; }');
        $this->createFile('files/photo.jpg', 'binary');

        $service = $this->service($this->unlicensedPolicy());

        ['summary' => $summary, 'invalidPaths' => $invalid] = $service->buildSelection([
            'files/app.css',
            'files/photo.jpg',       // wrong extension
            'files/../../../etc/passwd', // traversal
            'not/under/upload/x.css',    // outside upload dir
        ]);

        self::assertSame(1, $summary->totalCount);
        self::assertSame('files/app.css', $summary->files[0]['path']);
        self::assertCount(3, $invalid);
    }

    public function testMinifyFilesRewritesFileCreatesBackupAndReturnsCorrectCounts(): void
    {
        $original = "/* header comment */\n.a {\n    color:   red;\n}\n\n.b {\n    margin: 0;\n}\n";
        $this->createFile('files/app.css', $original);

        $stack   = $this->paidPolicy();
        $service = $this->service($stack);

        ['summary' => $summary] = $service->buildSelection(['files/app.css']);
        $result = $service->minifyFiles($summary, 'tester');

        self::assertSame(1, $result->processedCount);
        self::assertSame(1, $result->minifiedCount);
        self::assertSame(0, $result->skippedCount);
        self::assertSame(0, $result->failedCount);
        self::assertSame(\strlen($original), $result->bytesBefore);
        self::assertLessThan($result->bytesBefore, $result->bytesAfter);

        $newContent = (string) file_get_contents($this->projectDir . '/files/app.css');
        self::assertNotSame($original, $newContent);
        self::assertLessThan(\strlen($original), \strlen($newContent));

        // A backup of the original bytes exists under the batch's backup directory.
        $backupDir = $this->projectDir . '/var/fi_minify_backups/' . $result->batchId;
        self::assertDirectoryExists($backupDir);

        $manifestLine = (string) file_get_contents($backupDir . '/manifest.jsonl');
        $manifest     = json_decode(trim($manifestLine), true);
        self::assertSame('files/app.css', $manifest['path']);

        $backupContent = file_get_contents($backupDir . '/' . $manifest['token']);
        self::assertSame($original, $backupContent);
    }

    public function testMinifyFilesSkipsAnAlreadyMinimalFileWithoutWritingOrBackingUp(): void
    {
        // No whitespace/comments for the minifier to strip — the smallest possible valid statement.
        $original = 'var a=1;';
        $this->createFile('files/tiny.js', $original);

        $stack   = $this->paidPolicy();
        $service = $this->service($stack);

        ['summary' => $summary] = $service->buildSelection(['files/tiny.js']);
        $result = $service->minifyFiles($summary, 'tester');

        self::assertSame(0, $result->minifiedCount);
        self::assertSame(1, $result->skippedCount);
        self::assertSame(0, $result->failedCount);

        self::assertSame($original, file_get_contents($this->projectDir . '/files/tiny.js'));
        self::assertDirectoryDoesNotExist($this->projectDir . '/var/fi_minify_backups/' . $result->batchId);
    }

    public function testAFreshlyMinifiedFileIsFlaggedAsMinifiedOnTheNextListFiles(): void
    {
        $original = "/* header comment */\n.a {\n    color:   red;\n}\n";
        $this->createFile('files/app.css', $original);

        $stack = $this->paidPolicy();

        // Before minifying, plain "app.css" has no filename hint and no registry entry yet.
        $before = $this->service($stack)->listFiles();
        self::assertFalse($before[0]->looksMinified);

        ['summary' => $summary] = $this->service($stack)->buildSelection(['files/app.css']);
        $this->service($stack)->minifyFiles($summary, 'tester');

        // Same path, now at its new (smaller) size — a fresh MinifyService instance backed by the
        // same persisted registry file must report it as minified.
        $after = $this->service($stack)->listFiles();
        self::assertTrue($after[0]->looksMinified);
    }

    public function testASkippedAlreadyMinimalFileIsAlsoFlaggedAsMinified(): void
    {
        $original = 'var a=1;';
        $this->createFile('files/tiny.js', $original);

        $stack = $this->paidPolicy();

        ['summary' => $summary] = $this->service($stack)->buildSelection(['files/tiny.js']);
        $result = $this->service($stack)->minifyFiles($summary, 'tester');
        self::assertSame(1, $result->skippedCount);

        $after = $this->service($stack)->listFiles();
        self::assertTrue($after[0]->looksMinified);
    }

    public function testReplacingAMinifiedFileWithDifferentContentClearsTheBadge(): void
    {
        $original = "/* header comment */\n.a {\n    color:   red;\n}\n";
        $this->createFile('files/app.css', $original);

        $stack = $this->paidPolicy();

        ['summary' => $summary] = $this->service($stack)->buildSelection(['files/app.css']);
        $this->service($stack)->minifyFiles($summary, 'tester');
        self::assertTrue($this->service($stack)->listFiles()[0]->looksMinified);

        // Someone re-uploads a fresh, differently-sized, unminified file to the same path.
        $this->createFile('files/app.css', '/* a brand new, much longer, unminified stylesheet */ .b { color: blue; }');

        self::assertFalse($this->service($stack)->listFiles()[0]->looksMinified);
    }

    public function testMinifyFilesThrowsWhenEntitlementIsDenied(): void
    {
        $this->createFile('files/app.css', '.a { color: red; }');

        $stack   = $this->unlicensedPolicy();
        $service = $this->service($stack);

        ['summary' => $summary] = $service->buildSelection(['files/app.css']);

        $this->expectException(EntitlementDeniedException::class);
        $service->minifyFiles($summary, 'tester');
    }
}

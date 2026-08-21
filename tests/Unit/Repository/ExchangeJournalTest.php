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
use Vtinnovations\FileInspector\Repository\ExchangeJournal;

final class ExchangeJournalTest extends TestCase
{
    private string $projectDir;
    private ExchangeJournal $journal;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/fi-journal-' . bin2hex(random_bytes(6));
        $this->journal    = new ExchangeJournal($this->projectDir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->projectDir . '/var/file_inspector/state/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->projectDir . '/var/file_inspector/state');
        @rmdir($this->projectDir . '/var/file_inspector');
        @rmdir($this->projectDir . '/var');
        @rmdir($this->projectDir);
    }

    public function testAnUnseenRequestIsUnknown(): void
    {
        self::assertNull($this->journal->find('req-1'));
        self::assertFalse($this->journal->nonceSpent('nonce-1'));
    }

    public function testARememberedRequestIsFoundWithItsBodyFingerprintAndVersion(): void
    {
        $this->journal->remember('req-1', 'nonce-1', hash('sha256', 'body'), 9);

        $entry = $this->journal->find('req-1');

        self::assertNotNull($entry);
        self::assertSame(hash('sha256', 'body'), $entry['body']);
        self::assertSame(9, $entry['version']);
        self::assertTrue($this->journal->nonceSpent('nonce-1'));
    }

    public function testTheNonceIsStoredOnlyAsAOneWayDigest(): void
    {
        $this->journal->remember('req-1', 'super-secret-nonce', hash('sha256', 'body'), 9);

        $raw = (string) file_get_contents($this->projectDir . '/var/file_inspector/state/deliveries.json');

        self::assertStringNotContainsString('super-secret-nonce', $raw);
        self::assertStringContainsString(hash('sha256', 'super-secret-nonce'), $raw);
    }

    public function testEntriesSurviveANewInstanceSoARetryIsStillRecognised(): void
    {
        $this->journal->remember('req-1', 'nonce-1', hash('sha256', 'body'), 9);

        $reopened = new ExchangeJournal($this->projectDir);

        self::assertNotNull($reopened->find('req-1'));
        self::assertTrue($reopened->nonceSpent('nonce-1'));
    }
}

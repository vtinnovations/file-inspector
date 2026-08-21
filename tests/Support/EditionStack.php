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

namespace Vtinnovations\FileInspector\Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Vtinnovations\FileInspector\Repository\EditionNotes;
use Vtinnovations\FileInspector\Repository\EditionRecordStore;
use Vtinnovations\FileInspector\Repository\ExchangeJournal;
use Vtinnovations\FileInspector\Service\DeliveryAuthenticator;
use Vtinnovations\FileInspector\Service\EditionRegistrar;
use Vtinnovations\FileInspector\Service\EditionResolver;
use Vtinnovations\FileInspector\Service\EntitlementPolicy;
use Vtinnovations\FileInspector\Service\HostInventory;

/**
 * The real components, wired together over a temporary project directory.
 *
 * Nothing here is a test double except the HTTP client and the database connection: the point of
 * these tests is that the actual chain — signature, seal, host policy, atomic activation, journal —
 * behaves as specified end to end.
 */
final readonly class EditionStack
{
    public function __construct(
        public RecordFactory $factory,
        public string $projectDir,
        public MockHttpClient $client,
        public EditionRecordStore $store,
        public ExchangeJournal $journal,
        public EditionNotes $notes,
        public HostInventory $hosts,
        public EditionResolver $resolver,
        public EditionRegistrar $registrar,
        public DeliveryAuthenticator $authenticator,
        public EntitlementPolicy $policy,
    ) {
    }

    public function cleanUp(): void
    {
        $this->remove($this->projectDir);
    }

    private function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->remove($path) : @unlink($path);
        }

        @rmdir($dir);
    }
}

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

namespace Vtinnovations\FileInspector\Migration;

use Contao\CoreBundle\Migration\AbstractMigration;
use Contao\CoreBundle\Migration\MigrationResult;

/**
 * Moves the pre-relocation edition state into the transactional store.
 *
 * The earlier layout kept three loose files directly in var/file_inspector/: the record, a
 * bookkeeping file that also held the key, and a replay ledger. The current store keeps the record
 * and its seal together under var/file_inspector/state/, and the key is read from the signed
 * record instead of a file anyone can edit.
 *
 * Both stores must never be readable at once, or they could disagree about what is installed. The
 * record itself is relocated here; the bookkeeping and ledger files are simply removed, because
 * neither carried anything that survives the move — the record supplies the key, and a replay entry
 * older than this upgrade is well outside any retry window.
 *
 * Idempotent: once the old files are gone, shouldRun() is false. The store performs the same
 * relocation lazily on first read, so an installation that never runs migrations is not stranded.
 */
final class RelocateEditionStateMigration extends AbstractMigration
{
    private readonly string $base;

    public function __construct(string $projectDir)
    {
        $this->base = rtrim($projectDir, '/\\') . '/var/file_inspector';
    }

    public function getName(): string
    {
        return 'File Inspector: relocate edition state into the transactional store';
    }

    public function shouldRun(): bool
    {
        foreach ($this->legacyPaths() as $path) {
            if (is_file($path)) {
                return true;
            }
        }

        return false;
    }

    public function run(): MigrationResult
    {
        $record = $this->base . '/license.json';
        $target = $this->base . '/state/record.json';
        $moved  = false;

        if (is_file($record) && !is_file($target)) {
            if (!is_dir(\dirname($target)) && !@mkdir(\dirname($target), 0750, true) && !is_dir(\dirname($target))) {
                return $this->createResult(false, 'The state directory could not be created.');
            }

            $moved = @rename($record, $target);

            if ($moved) {
                @chmod($target, 0640);
            }
        }

        foreach ($this->legacyPaths() as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        return $this->createResult(true, $moved
            ? 'The stored record was relocated; an update is required before it grants anything again.'
            : 'Superseded edition state files were removed.');
    }

    /** @return list<string> */
    private function legacyPaths(): array
    {
        return [
            $this->base . '/license.json',
            $this->base . '/runtime.json',
            $this->base . '/license-updates.json',
        ];
    }
}

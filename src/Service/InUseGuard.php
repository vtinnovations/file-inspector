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

namespace Vtinnovations\FileInspector\Service;

use Vtinnovations\FileInspector\Dto\SelectionSummary;
use Vtinnovations\FileInspector\Runner\NormalScanRunner;

/**
 * Re-checks a delete selection against the references that exist *now*.
 *
 * A results page can be hours old, and the status it posts back comes from the browser.
 * Between the scan and the click someone may have put the file into a page, a layout or a
 * template. Every delete path asks this guard first, so a file that is referenced at the
 * moment of deletion is kept, and the operator is told where it is used.
 *
 * It uses exactly what a Normal scan uses (all Normal collectors, folder expansion, CSS
 * dependencies). UNCERTAIN files are not blocked: they were offered for review on purpose.
 */
final class InUseGuard
{
    public function __construct(
        private readonly NormalScanRunner $normalRunner,
        private readonly FileRegistry $fileRegistry,
    ) {
    }

    /**
     * @return array{0: SelectionSummary, 1: array<string, string>}
     *         the selection without files in use, and path => where it is used
     */
    public function withoutFilesInUse(SelectionSummary $summary): array
    {
        if (0 === $summary->totalCount) {
            return [$summary, []];
        }

        [$evidenceMap] = $this->normalRunner->collectEvidence();
        $pathToKey     = $this->fileRegistry->getPathToUuidMap();

        $keep  = [];
        $inUse = [];

        foreach ($summary->files as $file) {
            $key      = $pathToKey[$file['path']] ?? null;
            $evidence = null !== $key ? ($evidenceMap[$key] ?? []) : [];

            if ([] === $evidence) {
                $keep[] = $file;
                continue;
            }

            $inUse[$file['path']] = $evidence[0]->describe();
        }

        if ([] === $inUse) {
            return [$summary, []];
        }

        $uncertain = \count(array_filter($keep, static fn (array $f): bool => 'UNCERTAIN' === $f['status']));

        return [
            new SelectionSummary(\count($keep), (int) array_sum(array_column($keep, 'size')), $uncertain, $keep),
            $inUse,
        ];
    }
}

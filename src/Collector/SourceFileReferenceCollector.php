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

namespace Vtinnovations\FileInspector\Collector;

use Vtinnovations\FileInspector\DeepScan\ReferenceIndex;
use Vtinnovations\FileInspector\Dto\FileReference;
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;
use Vtinnovations\FileInspector\Service\FileRegistry;

/**
 * Emits file references discovered in project source files (PHP, Twig, HTML,
 * CSS, SCSS, JS, JSON, YAML, XML, …) by the Deep Scan engine.
 *
 * This collector's sole responsibility is translation: it reads the pre-built
 * ReferenceIndex and converts each entry into the FileReference objects that
 * the orchestrator expects.
 *
 * UUID entries are used directly. Path entries are resolved to UUIDs through
 * the FileRegistry path-to-uuid map (loaded once and shared across all
 * collectors). Extracted paths with no matching DBAFS entry are silently
 * skipped — they reference a file that Contao does not track.
 *
 * Evidence table/column/recordId fields are repurposed for source provenance:
 *   table     → project-relative source file path  (e.g. "src/Resources/views/page.html.twig")
 *   column    → literal "source" (constant marker, not a DB column)
 *   recordId  → 1-based line number within the source file
 *
 * ReferenceEvidence::describe() recognises the "source_" match-type prefix and
 * renders this as "src/…/page.html.twig:42" in the backend table.
 */
final class SourceFileReferenceCollector implements DeepScanCollectorInterface
{
    public function __construct(
        private readonly ReferenceIndex $index,
        private readonly FileRegistry $fileRegistry,
    ) {
    }

    public function collect(): iterable
    {
        $pathToUuid = $this->fileRegistry->getPathToUuidMap();

        foreach ($this->index->build() as $extracted => $hits) {
            $uuid = $this->resolveUuid($extracted, $hits[0]['isUuid'], $pathToUuid);

            if (null === $uuid) {
                continue;
            }

            foreach ($hits as $hit) {
                yield new FileReference(
                    $uuid,
                    new ReferenceEvidence(
                        $hit['file'],
                        'source',
                        $hit['line'],
                        $hit['matchedValue'],
                        $hit['matchType'],
                    ),
                );
            }
        }
    }

    /**
     * @param array<string, string> $pathToUuid
     */
    private function resolveUuid(string $extracted, bool $isUuid, array $pathToUuid): ?string
    {
        if ($isUuid) {
            // ContentScanner normalises UUID matches to lower-case — use directly.
            return $extracted;
        }

        // Path match: look up in the DBAFS registry. Returns null when the path
        // is not registered (file outside tl_files or upload directory).
        return $pathToUuid[$extracted] ?? null;
    }
}

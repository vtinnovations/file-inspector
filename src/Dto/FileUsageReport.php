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

namespace Vtinnovations\FileInspector\Dto;

/**
 * Aggregated, display-ready view of everywhere a single file is used, built
 * entirely from a stored {@see ScanReport} — no scanning is performed.
 *
 * References are split into three buckets matching the File Usage Explorer
 * layout: database records, templates, and other source files (grouped by
 * language/type).
 */
final readonly class FileUsageReport
{
    /**
     * @param list<DbUsageReference>                 $dbReferences
     * @param list<TemplateUsageReference>           $templateReferences
     * @param array<string, list<SourceUsageReference>> $sourceGroups   typeLabel => references
     */
    public function __construct(
        /** Upload-relative file path, e.g. "files/images/logo.png". */
        public string $path,
        /** Base file name, e.g. "logo.png". */
        public string $name,
        /** File size in bytes, as recorded by the scan. */
        public int $size,
        public \DateTimeImmutable $modifiedAt,
        /** Whether the file still exists on disk at explorer time. */
        public bool $exists,
        /** Total confirmed references recorded by the scan (may exceed the shown count). */
        public int $usageCount,
        /** Whether $usageCount was capped during the scan (more usages may exist). */
        public bool $capped,
        public array $dbReferences = [],
        public array $templateReferences = [],
        public array $sourceGroups = [],
    ) {
    }

    public function dbCount(): int
    {
        return \count($this->dbReferences);
    }

    public function templateCount(): int
    {
        return \count($this->templateReferences);
    }

    public function sourceCount(): int
    {
        $n = 0;

        foreach ($this->sourceGroups as $group) {
            $n += \count($group);
        }

        return $n;
    }
}

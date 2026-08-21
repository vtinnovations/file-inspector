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

use Vtinnovations\FileInspector\Dto\FileReference;

/**
 * A reference collector reports every file reference it can find in its domain.
 *
 * Implementations are tagged automatically (see config/services.yaml) and are
 * injected into the orchestrator as a tagged iterator. To support a new source
 * of references (e.g. inline tl_content links, CSS, news teasers, ...) just add
 * a new class implementing this interface — no other change is required.
 *
 * Each yielded {@see FileReference} carries both the resolved UUID and the
 * {@see \Vtinnovations\FileInspector\Dto\ReferenceEvidence} describing where
 * the reference was found, so the orchestrator can attach provenance
 * information to every scan result.
 */
interface ReferenceCollectorInterface
{
    /**
     * @return iterable<FileReference>
     */
    public function collect(): iterable;
}

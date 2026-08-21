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

/**
 * Raised at a feature boundary when an operation was reached without the entitlement it requires.
 *
 * The backend module checks before it dispatches, so this should never surface in normal use. It
 * exists because "checked at the entry point" is not the same as "enforced": a future caller, a
 * console command or a direct service call must hit the same wall.
 *
 * `capability` is a machine code for messaging; the message itself is generic.
 */
final class EntitlementDeniedException extends \RuntimeException
{
    public function __construct(public readonly string $capability, public readonly bool $paidRequired = true)
    {
        parent::__construct('This operation is not available with the current edition.');
    }
}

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
 * How this bundle names itself to the vendor exchange, and which edition schema it understands.
 *
 * Three identifiers, none of them interchangeable:
 *
 *   PRODUCT_ID   the catalogue alias, sent as `product_id` — what the vendor looks the product up
 *                by, so it must match exactly.
 *   SLUG         the alias without its `vt-` prefix, sent as `project_slug` and signed into every
 *                record. It is checked locally, so a record issued for another product cannot be
 *                dropped into this installation. It also forms the delivery path below.
 *   PROJECT      the human-readable title. Sent for completeness only: it is never compared,
 *                precisely because a product can be renamed without invalidating installations.
 */
final class EditionProfile
{
    public const PROJECT = 'File Inspector';
    public const SLUG    = 'file-inspector';
    public const PRODUCT_ID = 'vt-file-inspector';

    /** The record schema this build understands. A different one may mean something else field for field. */
    public const SCHEMA = 2;

    /**
     * The public path the vendor delivers record updates to. Fixed by the exchange contract, which
     * is why this one name stays explicit while the code behind it does not.
     */
    public const DELIVERY_PATH = '/rest/api/v1/' . self::SLUG . '-license-updater';
}

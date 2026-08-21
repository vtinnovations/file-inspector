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

namespace Vtinnovations\FileInspector;

use Symfony\Component\HttpKernel\Bundle\Bundle;

class FileInspector extends Bundle
{
    public function getPath(): string
    {
        return \dirname(__DIR__);
    }
}
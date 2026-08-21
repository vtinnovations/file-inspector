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

namespace Vtinnovations\FileInspector\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Vtinnovations\FileInspector\Service\CanonicalForm;

/**
 * vt-one/canonical-json-v1. Every rule here is shared with the signing side; a change that is not
 * made on both sides breaks every signature, so these are fixed vectors rather than examples.
 */
final class CanonicalFormTest extends TestCase
{
    private CanonicalForm $form;

    protected function setUp(): void
    {
        $this->form = new CanonicalForm();
    }

    public function testObjectKeysAreSortedRecursivelyAndSignatureIsRemoved(): void
    {
        self::assertSame(
            '{"a":1,"b":{"x":1,"y":2},"c":3}',
            $this->form->signedBytes(['c' => 3, 'b' => ['y' => 2, 'x' => 1], 'a' => 1, 'signature' => 'ignored']),
        );
    }

    public function testListOrderIsPreserved(): void
    {
        // The vendor sorts license_domains before signing; sorting here would repair a tampered
        // list instead of rejecting it.
        self::assertSame(
            '{"license_domains":["zeta.example.com","alpha.example.com"]}',
            $this->form->signedBytes(['license_domains' => ['zeta.example.com', 'alpha.example.com']]),
        );
    }

    public function testSlashesAndUnicodeAreNotEscaped(): void
    {
        self::assertSame(
            '{"note":"ü/ö","url":"https://www.v-t.one/api"}',
            $this->form->signedBytes(['url' => 'https://www.v-t.one/api', 'note' => 'ü/ö']),
        );
    }

    public function testScalarTypesArePreservedExactly(): void
    {
        self::assertSame(
            '{"expires":null,"lifetime":false,"version":7}',
            $this->form->signedBytes(['version' => 7, 'lifetime' => false, 'expires' => null]),
        );
    }

    public function testNestedSignatureFieldsAreNotStripped(): void
    {
        // Only the top-level signature signs nothing but itself away.
        self::assertSame(
            '{"integrity":{"signature":"inner"}}',
            $this->form->signedBytes(['signature' => 'outer', 'integrity' => ['signature' => 'inner']]),
        );
    }
}

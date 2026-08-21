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
use Vtinnovations\FileInspector\Service\ReleaseAnchors;
use Vtinnovations\FileInspector\Service\SealedPackageReader;
use Vtinnovations\FileInspector\Tests\Support\RecordFactory;

final class SealedPackageReaderTest extends TestCase
{
    private RecordFactory $factory;
    private string $record;

    protected function setUp(): void
    {
        $this->factory = new RecordFactory();
        $this->record  = $this->factory->record();
    }

    public function testReturnsTheExactBytesWhenTheSealHoldsUp(): void
    {
        self::assertSame(
            $this->record,
            $this->reader()->open(base64_encode($this->record), $this->factory->seal($this->record)),
        );
    }

    public function testMismatchedMd5IsRefusedEvenWithAValidSignature(): void
    {
        $seal = $this->factory->seal($this->record, ['license_md5' => md5('something else')]);

        self::assertNull($this->reader()->open(base64_encode($this->record), $seal));
    }

    public function testASwappedPayloadIsRefused(): void
    {
        // Another record, genuinely signed in its own right, delivered under this seal.
        $other = $this->factory->record(['license_version' => 1]);

        self::assertNull($this->reader()->open(base64_encode($other), $this->factory->seal($this->record)));
    }

    public function testRecomputingTheMd5OverEditedBytesDoesNotHelp(): void
    {
        // The exact attack the seal exists for: edit the record, recompute the digest, leave the
        // signature alone. The signature is checked before the digest is trusted at all.
        $edited = $this->factory->record(['license_package' => 'enterprise']);
        $seal   = $this->factory->seal($this->record);

        $seal['license_md5'] = md5($edited);

        self::assertNull($this->reader()->open(base64_encode($edited), $seal));
    }

    public function testAnUnknownKeyIdIsRefused(): void
    {
        $seal = $this->factory->seal($this->record, [], 'some-other-key');

        self::assertNull($this->reader()->open(base64_encode($this->record), $seal));
    }

    public function testAnAlgorithmOutsideTheAllowlistIsRefused(): void
    {
        $seal = $this->factory->seal($this->record, ['signature_algorithm' => 'rsa-sha256']);

        self::assertNull($this->reader()->open(base64_encode($this->record), $seal));
    }

    public function testARecordPurposeKeyCannotVerifyASeal(): void
    {
        $reader = new SealedPackageReader(new CanonicalForm(), $this->factory->anchors(['record']));

        self::assertNull($reader->open(base64_encode($this->record), $this->factory->seal($this->record)));
    }

    public function testNonCanonicalBase64IsRefused(): void
    {
        $seal = $this->factory->seal($this->record);

        self::assertNull($this->reader()->open('!!!not base64!!!', $seal));
        self::assertNull($this->reader()->open('', $seal));
        // Whitespace inside the payload is a different byte sequence than the one that was signed.
        self::assertNull($this->reader()->open(chunk_split(base64_encode($this->record), 20, "\n"), $seal));
    }

    public function testASealForAnotherProductIsRefused(): void
    {
        $seal = $this->factory->seal($this->record, ['project_slug' => 'brickie']);

        self::assertNull($this->reader()->open(base64_encode($this->record), $seal));
    }

    public function testAnEmptyAnchorSetRefusesEverything(): void
    {
        $reader = new SealedPackageReader(new CanonicalForm(), new ReleaseAnchors([]));

        self::assertNull($reader->open(base64_encode($this->record), $this->factory->seal($this->record)));
    }

    private function reader(): SealedPackageReader
    {
        return new SealedPackageReader(new CanonicalForm(), $this->factory->anchors());
    }
}

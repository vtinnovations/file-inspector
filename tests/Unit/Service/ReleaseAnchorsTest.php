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
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Vtinnovations\FileInspector\DependencyInjection\FileInspectorExtension;
use Vtinnovations\FileInspector\Service\ReleaseAnchors;

/**
 * The trust anchor is the one thing that cannot be got wrong quietly: with the wrong material every
 * record fails, and with no material at all the build cannot judge anything.
 */
final class ReleaseAnchorsTest extends TestCase
{
    /** The approved production key for this signing policy, and the fingerprint that describes it. */
    private const APPROVED_KEY = 'qllgm+66FUVBFJ3O68ICFG8b37dR+9jMfr1+4/pSygE=';
    private const APPROVED_FINGERPRINT = 'edcd614e70c59ce092ee08b2541b2aa226598dcf721e3ef36e8bfd7a6ea38316';

    public function testTheShippedRingIsNotEmptyAndHoldsTheApprovedKey(): void
    {
        $anchors = $this->shipped();

        self::assertFalse($anchors->isEmpty(), 'A release must never ship without verification material.');
        self::assertContains('vtone-2026a', $anchors->ids());

        $key = $anchors->find('vtone-2026a', 'ed25519', ReleaseAnchors::PURPOSE_ENVELOPE);

        self::assertNotNull($key);
        self::assertSame(self::APPROVED_FINGERPRINT, hash('sha256', $key));
        self::assertSame(self::APPROVED_KEY, base64_encode($key));
    }

    public function testTheFingerprintPrefixResolvesToTheSameKey(): void
    {
        // Earlier packets named the key by its fingerprint prefix; both selectors are pinned to the
        // one approved key, so a naming change is not a lockout.
        $anchors = $this->shipped();

        self::assertSame(
            $anchors->find('vtone-2026a', 'ed25519', ReleaseAnchors::PURPOSE_RECORD),
            $anchors->find('edcd614e70c59ce0', 'ed25519', ReleaseAnchors::PURPOSE_RECORD),
        );
    }

    public function testAShippedKeyVerifiesThroughTheProductionCodePath(): void
    {
        // A signature made with the approved key's private half is not available here, so this
        // proves the pinned bytes are a structurally usable Ed25519 key: verification runs and
        // returns false rather than erroring. Cross-system vectors remain a vendor dependency.
        $key = $this->shipped()->find('vtone-2026a', 'ed25519', ReleaseAnchors::PURPOSE_RECORD);

        self::assertNotNull($key);
        self::assertFalse(sodium_crypto_sign_verify_detached(str_repeat("\0", SODIUM_CRYPTO_SIGN_BYTES), 'payload', $key));
    }

    public function testUnknownIdAlgorithmAndPurposeAreAllRefused(): void
    {
        $anchors = $this->shipped();

        self::assertNull($anchors->find('vtone-2027z', 'ed25519', ReleaseAnchors::PURPOSE_RECORD));
        self::assertNull($anchors->find('vtone-2026a', 'rsa-sha256', ReleaseAnchors::PURPOSE_RECORD));
        self::assertNull($anchors->find('vtone-2026a', 'ed25519', 'made-up-purpose'));
    }

    public function testStructurallyInvalidMaterialIsDropped(): void
    {
        $anchors = new ReleaseAnchors([
            ['id' => 'empty', 'algorithm' => 'ed25519', 'key' => '', 'purposes' => ['record']],
            ['id' => 'placeholder', 'algorithm' => 'ed25519', 'key' => 'REPLACE_ME', 'purposes' => ['record']],
            ['id' => 'zeroed', 'algorithm' => 'ed25519', 'key' => base64_encode(str_repeat("\0", 32)), 'purposes' => ['record']],
            ['id' => 'short', 'algorithm' => 'ed25519', 'key' => base64_encode('too-short'), 'purposes' => ['record']],
            ['id' => 'wrong-alg', 'algorithm' => 'rsa', 'key' => base64_encode(random_bytes(32)), 'purposes' => ['record']],
            ['id' => 'no-purpose', 'algorithm' => 'ed25519', 'key' => base64_encode(random_bytes(32)), 'purposes' => []],
            ['id' => 'bad-fingerprint', 'algorithm' => 'ed25519', 'key' => base64_encode(random_bytes(32)),
                'fingerprint' => str_repeat('a', 64), 'purposes' => ['record']],
        ]);

        self::assertTrue($anchors->isEmpty());
        self::assertSame([], $anchors->usableFor(ReleaseAnchors::PURPOSE_RECORD));
    }

    public function testRetiredAndNotYetActiveKeysAreOutsideTheirWindow(): void
    {
        $key     = base64_encode(random_bytes(32));
        $anchors = new ReleaseAnchors([
            ['id' => 'retired', 'algorithm' => 'ed25519', 'key' => $key, 'purposes' => ['record'], 'from' => 0, 'until' => 1000],
            ['id' => 'future', 'algorithm' => 'ed25519', 'key' => $key, 'purposes' => ['record'], 'from' => 4_000_000_000],
        ]);

        self::assertFalse($anchors->isEmpty(), 'The material is valid; only its window has passed.');
        self::assertNull($anchors->find('retired', 'ed25519', ReleaseAnchors::PURPOSE_RECORD, 2000));
        self::assertNull($anchors->find('future', 'ed25519', ReleaseAnchors::PURPOSE_RECORD, 2000));
        self::assertNotNull($anchors->find('retired', 'ed25519', ReleaseAnchors::PURPOSE_RECORD, 500));
        self::assertSame([], $anchors->usableFor(ReleaseAnchors::PURPOSE_RECORD, 2000));
    }

    /** The ring exactly as the container builds it for a release. */
    private function shipped(): ReleaseAnchors
    {
        $container = new ContainerBuilder();
        (new FileInspectorExtension())->load([], $container);

        /** @var list<array<string, mixed>> $anchors */
        $anchors = $container->getParameter('fi.release_anchors');

        return new ReleaseAnchors($anchors);
    }
}

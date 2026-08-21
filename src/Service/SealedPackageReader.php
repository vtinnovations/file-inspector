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

use Vtinnovations\FileInspector\Dto\EditionProfile;

/**
 * Opens a delivered package and hands back the exact bytes it carries — but only if the seal that
 * accompanies them holds up.
 *
 * The record inside carries its own signature proving the *terms* are genuine. The seal proves the
 * *delivery* is: that these exact bytes, at this version, are what the vendor published. Without it,
 * a genuinely signed but stale or foreign record could be substituted wholesale and the record
 * signature alone would not notice.
 *
 * Order is deliberate and not interchangeable:
 *
 *   1. strict Base64 decode — no whitespace, no alternate padding;
 *   2. the seal's own signature, against the key it names;
 *   3. only then the MD5 it declares, compared against the exact decoded bytes.
 *
 * MD5 is an exact-byte tripwire, nothing more. Trusting it before the signature would be trusting an
 * attacker's arithmetic: recomputing a digest over edited bytes is trivial.
 */
final class SealedPackageReader
{
    public function __construct(
        private readonly CanonicalForm $canonicalForm,
        private readonly ReleaseAnchors $anchors,
    ) {
    }

    /**
     * @param string               $payloadB64 the delivery's `license_payload_b64`
     * @param array<string, mixed> $seal       the delivery's `integrity` block
     *
     * @return string|null the exact bytes to store, or null if anything at all failed
     */
    public function open(string $payloadB64, array $seal): ?string
    {
        $bytes = $this->decodeStrict($payloadB64);

        if (null === $bytes) {
            return null;
        }

        if (!$this->describesThisProduct($seal)) {
            return null;
        }

        if (!$this->sealVerifies($seal)) {
            return null;
        }

        $md5 = strtolower(trim((string) ($seal['license_md5'] ?? '')));

        if (32 !== \strlen($md5) || !ctype_xdigit($md5) || !hash_equals($md5, md5($bytes))) {
            return null;
        }

        return $bytes;
    }

    /**
     * Base64 that decodes and re-encodes to itself. Anything else — embedded newlines, missing
     * padding, an alternate alphabet — is a different byte sequence than the one that was signed.
     */
    private function decodeStrict(string $payloadB64): ?string
    {
        $payloadB64 = trim($payloadB64);
        $bytes      = base64_decode($payloadB64, true);

        if (false === $bytes || '' === $bytes || base64_encode($bytes) !== $payloadB64) {
            return null;
        }

        return $bytes;
    }

    /**
     * @param array<string, mixed> $seal
     */
    private function describesThisProduct(array $seal): bool
    {
        return EditionProfile::SLUG === (string) ($seal['project_slug'] ?? '')
            && \is_int($seal['license_version'] ?? null)
            && (int) $seal['license_version'] > 0;
    }

    /**
     * @param array<string, mixed> $seal
     */
    private function sealVerifies(array $seal): bool
    {
        $signature = base64_decode((string) ($seal['signature'] ?? ''), true);

        if (false === $signature || \strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        // Unlike the record, the seal names its key and algorithm, so exactly one is selected. An id
        // this build does not hold is a refusal, never a reason to fall back to another key.
        $key = $this->anchors->find(
            (string) ($seal['key_id'] ?? ''),
            (string) ($seal['signature_algorithm'] ?? ''),
            ReleaseAnchors::PURPOSE_ENVELOPE,
        );

        if (null === $key) {
            return false;
        }

        try {
            $canonical = $this->canonicalForm->signedBytes($seal);
        } catch (\JsonException) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signature, $canonical, $key);
    }
}

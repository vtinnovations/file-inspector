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

namespace Vtinnovations\FileInspector\Tests\Support;

use Vtinnovations\FileInspector\Service\CanonicalForm;
use Vtinnovations\FileInspector\Service\ReleaseAnchors;

/**
 * Builds signed records and seals for the tests.
 *
 * A test keypair is generated per instance: the production anchor can only verify material the
 * vendor signed, so no test may depend on it for a positive case. That the pinned production anchor
 * is present, correct and structurally usable is asserted separately, in ReleaseAnchorsTest.
 */
final class RecordFactory
{
    public readonly string $secretKey;
    public readonly string $publicKeyB64;

    private readonly CanonicalForm $canonicalForm;

    public function __construct()
    {
        $keypair = sodium_crypto_sign_keypair();

        $this->secretKey     = sodium_crypto_sign_secretkey($keypair);
        $this->publicKeyB64  = base64_encode(sodium_crypto_sign_publickey($keypair));
        $this->canonicalForm = new CanonicalForm();
    }

    /** @param list<string> $purposes */
    public function anchors(array $purposes = ['record', 'envelope', 'request'], string $id = 'test-2026a'): ReleaseAnchors
    {
        return new ReleaseAnchors([[
            'id'        => $id,
            'algorithm' => 'ed25519',
            'key'       => $this->publicKeyB64,
            'purposes'  => $purposes,
        ]]);
    }

    /**
     * @param array<string, mixed> $overrides fields to replace; null removes a field
     *
     * @return array<string, mixed>
     */
    public function payload(array $overrides = []): array
    {
        $payload = [
            'schema_version'      => 2,
            'project'             => 'File Inspector',
            'project_slug'        => 'file-inspector',
            'license_key'         => 'FI-TEST-0000-1234',
            'license_domain'      => 'example.com',
            'license_domains'     => ['example.com', 'staging.example.com'],
            'license_max_domains' => 3,
            'license_package'     => 'pro',
            'license_features'    => [],
            'license_version'     => 7,
            'license_issued_at'   => 1_784_000_000,
            'license_starts_at'   => 1_784_000_000,
            'license_expires_at'  => time() + 86400,
            'license_lifetime'    => false,
            'license_verified_at' => 1_784_880_547,
            'free_available'      => true,
            'validation_status'   => 'valid',
        ];

        foreach ($overrides as $key => $value) {
            if (null === $value && \array_key_exists($key, $payload)) {
                unset($payload[$key]);
                continue;
            }

            $payload[$key] = $value;
        }

        return $payload;
    }

    /**
     * The exact bytes a record is stored as, signed over its canonical form.
     *
     * @param array<string, mixed> $overrides
     */
    public function record(array $overrides = [], ?string $secretKey = null): string
    {
        $payload              = $this->payload($overrides);
        $payload['signature'] = base64_encode(sodium_crypto_sign_detached(
            $this->canonicalForm->signedBytes($payload),
            $secretKey ?? $this->secretKey,
        ));

        return (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * A signed withdrawal: the packet a domain transfer sends the host the licence moved away from.
     *
     * Two things make it one, and both are the inverse of an issued record: the status, and the fact
     * that `license_domain` is deliberately *not* a member of `license_domains` — the remaining set
     * names where the licence went, not where it is being withdrawn from.
     *
     * @param array<string, mixed> $overrides
     */
    public function withdrawal(array $overrides = []): string
    {
        return $this->record($overrides + [
            'validation_status' => 'revoked',
            'license_domain'    => 'example.com',
            'license_domains'   => ['new.example.net'],
            'license_version'   => 8,
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public function seal(string $recordBytes, array $overrides = [], string $keyId = 'test-2026a'): array
    {
        $seal = [
            'project'             => 'File Inspector',
            'project_slug'        => 'file-inspector',
            'license_version'     => 7,
            'license_md5'         => md5($recordBytes),
            'generated_at'        => 1_784_880_547,
            'key_id'              => $keyId,
            'signature_algorithm' => 'ed25519',
        ];

        foreach ($overrides as $key => $value) {
            $seal[$key] = $value;
        }

        $seal['signature'] = base64_encode(sodium_crypto_sign_detached(
            $this->canonicalForm->signedBytes($seal),
            $this->secretKey,
        ));

        return $seal;
    }
}

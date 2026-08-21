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
 * The pinned verification material this release ships with.
 *
 * Only PUBLIC keys live here — they verify signatures, they cannot create them, and publishing them
 * costs nothing. The private counterpart never leaves vendor infrastructure. The material itself is
 * assembled in {@see \Vtinnovations\FileInspector\DependencyInjection\FileInspectorExtension}
 * so that the bytes and the logic that uses them do not sit in one place.
 *
 * Everything here fails closed. An unknown id, an algorithm outside the allowlist, a key of the
 * wrong length, a fingerprint that does not describe the key, a retired key or an empty set are all
 * refusals — never a reason to accept something unverified.
 */
final class ReleaseAnchors
{
    /** Purposes an anchor may be approved for; they are deliberately separate signature domains. */
    public const PURPOSE_RECORD   = 'record';
    public const PURPOSE_ENVELOPE = 'envelope';
    public const PURPOSE_REQUEST  = 'request';

    /** The only algorithm this build accepts. Anything else is refused rather than attempted. */
    private const ALGORITHM = 'ed25519';

    /** @var array<string, array{key: string, algorithm: string, purposes: list<string>, from: int, until: int|null}> */
    private array $byId = [];

    /** @var list<string> the ids that resolve to structurally valid material, for readiness checks */
    private array $ids = [];

    /**
     * @param list<array{id: string, aliases?: list<string>, algorithm: string, key: string,
     *                   fingerprint?: string, purposes: list<string>, from?: int, until?: int|null}> $anchors
     */
    public function __construct(array $anchors)
    {
        foreach ($anchors as $anchor) {
            $this->add($anchor);
        }
    }

    /**
     * True when this build cannot verify anything at all. A production artefact in that state is a
     * build fault, not a licensing decision, and is reported as one.
     */
    public function isEmpty(): bool
    {
        return [] === $this->byId;
    }

    /** @return list<string> */
    public function ids(): array
    {
        return $this->ids;
    }

    /**
     * The key a packet names, or null when this build does not hold it, holds it for another
     * purpose, knows it under another algorithm, or is outside its rotation window.
     */
    public function find(string $keyId, string $algorithm, string $purpose, ?int $now = null): ?string
    {
        $anchor = $this->byId[strtolower(trim($keyId))] ?? null;

        if (null === $anchor) {
            return null;
        }

        if (!hash_equals($anchor['algorithm'], strtolower(trim($algorithm)))) {
            return null;
        }

        if (!\in_array($purpose, $anchor['purposes'], true) || !$this->inWindow($anchor, $now)) {
            return null;
        }

        return $anchor['key'];
    }

    /**
     * Every key currently usable for a purpose.
     *
     * The record document names no key — by design, so a rotation does not invalidate records issued
     * under the outgoing one — so its signature is tried against all of them.
     *
     * @return list<string>
     */
    public function usableFor(string $purpose, ?int $now = null): array
    {
        $keys = [];

        foreach ($this->byId as $anchor) {
            if (\in_array($purpose, $anchor['purposes'], true) && $this->inWindow($anchor, $now)) {
                $keys[$anchor['key']] = true;
            }
        }

        return array_keys($keys);
    }

    /**
     * @param array<string, mixed> $anchor
     */
    private function add(array $anchor): void
    {
        $id        = strtolower(trim((string) ($anchor['id'] ?? '')));
        $algorithm = strtolower(trim((string) ($anchor['algorithm'] ?? '')));

        if ('' === $id || self::ALGORITHM !== $algorithm) {
            return;
        }

        $key = $this->decode((string) ($anchor['key'] ?? ''));

        if (null === $key) {
            return;
        }

        // A fingerprint is not a substitute for the key; it is a build-time assertion that the
        // fragments reassembled into the material that was actually approved.
        $fingerprint = strtolower(trim((string) ($anchor['fingerprint'] ?? '')));

        if ('' !== $fingerprint && !hash_equals(hash('sha256', $key), $fingerprint)) {
            return;
        }

        $purposes = array_values(array_filter(
            (array) ($anchor['purposes'] ?? []),
            static fn ($p): bool => \in_array($p, [self::PURPOSE_RECORD, self::PURPOSE_ENVELOPE, self::PURPOSE_REQUEST], true),
        ));

        if ([] === $purposes) {
            return;
        }

        $entry = [
            'key'       => $key,
            'algorithm' => $algorithm,
            'purposes'  => $purposes,
            'from'      => (int) ($anchor['from'] ?? 0),
            'until'     => isset($anchor['until']) && null !== $anchor['until'] ? (int) $anchor['until'] : null,
        ];

        foreach ([$id, ...array_values((array) ($anchor['aliases'] ?? []))] as $selector) {
            $selector = strtolower(trim((string) $selector));

            if ('' !== $selector) {
                $this->byId[$selector] = $entry;
            }
        }

        $this->ids[] = $id;
    }

    /**
     * @param array{from: int, until: int|null} $anchor
     */
    private function inWindow(array $anchor, ?int $now): bool
    {
        $now ??= time();

        return $now >= $anchor['from'] && (null === $anchor['until'] || $now <= $anchor['until']);
    }

    /** Raw 32 bytes, or null for anything that is not a usable Ed25519 public key. */
    private function decode(string $encoded): ?string
    {
        $encoded = trim($encoded);

        if ('' === $encoded) {
            return null;
        }

        $raw = base64_decode($encoded, true);

        if (false === $raw || \strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return null;
        }

        // An all-zero key is what a placeholder or a zeroed build artefact decodes to; it is never
        // a real Ed25519 public key.
        if (str_repeat("\0", SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) === $raw) {
            return null;
        }

        return $raw;
    }
}

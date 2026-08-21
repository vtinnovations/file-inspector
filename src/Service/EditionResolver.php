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
use Vtinnovations\FileInspector\Dto\EditionState;
use Vtinnovations\FileInspector\Repository\EditionRecordStore;

/**
 * Judges the stored record with no network access at all, and produces the one immutable result the
 * feature boundaries take as input.
 *
 * That is the whole point of the signed model: the common path never talks to the vendor, and the
 * record still cannot be forged, because only the vendor's private key can produce a signature that
 * matches the contents. Editing the file — extending the expiry, adding a host, upgrading the
 * package — invalidates the signature, and recomputing a checksum does not help.
 *
 * Order matters: cheap structural checks first, signature before any field is trusted, and the
 * host policy only over fields the signature already covers.
 */
final class EditionResolver
{
    private ?EditionState $state = null;

    public function __construct(
        private readonly EditionRecordStore $store,
        private readonly CanonicalForm $canonicalForm,
        private readonly ReleaseAnchors $anchors,
        private readonly HostInventory $hosts,
    ) {
    }

    /** The current result, resolved once per request. */
    public function state(): EditionState
    {
        return $this->state ??= $this->evaluateStored();
    }

    /** Forgets the memoised result; call after the stored record has been replaced. */
    public function reset(): void
    {
        $this->state = null;
    }

    /**
     * The full key, taken only from a record whose signature verifies.
     *
     * Deliberately independent of entitlement: a record may be authentic while the entitlement is
     * withheld for a domain, term or package reason, and the vendor still needs to hear from that
     * installation. Returns '' when there is no authentic record, in which case nothing is sent.
     */
    public function authenticatedKey(): string
    {
        $payload = $this->authenticatedPayload();

        return null === $payload ? '' : trim((string) ($payload['license_key'] ?? ''));
    }

    /**
     * The version of the authentic stored record, whatever this installation may do with it.
     *
     * Rollback protection compares against this rather than against the granted state: a record that
     * is authentic but withheld here must still not be replaceable by an older one.
     */
    public function authenticatedVersion(): int
    {
        $payload = $this->authenticatedPayload();

        return null === $payload ? 0 : (int) ($payload['license_version'] ?? 0);
    }

    /**
     * Judges bytes that are not (yet) stored, so a delivered record is never allowed to replace a
     * working one until it has been proven to hold up here as well.
     *
     * `$requestDomain`, when given, is the host that was named in the exchange: the signed
     * `license_domain` must equal it exactly, which is what stops a package issued for one
     * installation being applied to another within its delivery window.
     */
    public function evaluate(string $raw, ?string $requestDomain = null): EditionState
    {
        if ($this->anchors->isEmpty()) {
            return EditionState::withheld(EditionState::NO_ANCHORS);
        }

        $payload = $this->authenticate($raw);

        if (null === $payload) {
            return EditionState::withheld(EditionState::BAD_SIGNATURE);
        }

        // Everything below is trustworthy only because it is covered by the signature above.

        if (EditionProfile::SCHEMA !== ($payload['schema_version'] ?? null)) {
            return EditionState::withheld(EditionState::MALFORMED);
        }

        if (EditionProfile::SLUG !== (string) ($payload['project_slug'] ?? '')) {
            return EditionState::withheld(EditionState::WRONG_PRODUCT);
        }

        $version = (int) ($payload['license_version'] ?? 0);

        if ('valid' !== (string) ($payload['validation_status'] ?? '') || $version < 1) {
            return EditionState::withheld(EditionState::MALFORMED, $version);
        }

        if ('' === trim((string) ($payload['license_key'] ?? ''))) {
            return EditionState::withheld(EditionState::MALFORMED, $version);
        }

        // Issued before the exact-host set existed. Authentic, so it is kept as rollback material,
        // but nothing is invented locally to fill the gap: a refresh must supply it.
        if (!\array_key_exists('license_domains', $payload) || !\array_key_exists('license_max_domains', $payload)) {
            return EditionState::withheld(EditionState::REFRESH_REQUIRED, $version);
        }

        $domains = $this->signedHostSet($payload);

        if (null === $domains) {
            return EditionState::withheld(EditionState::MALFORMED, $version);
        }

        $maxDomains = $payload['license_max_domains'];

        // A positive integer allowance. 9999 reports an instance-bound product; it is not a
        // wildcard, and nothing here derives authority from it. The bound count is deliberately not
        // compared against it — lowering an allowance must not take bound installations dark.
        if (!\is_int($maxDomains) || $maxDomains < 1) {
            return EditionState::withheld(EditionState::MALFORMED, $version);
        }

        $operationDomain = $this->hosts->normalize((string) ($payload['license_domain'] ?? ''));

        if (null === $operationDomain
            || $operationDomain !== (string) $payload['license_domain']
            || !\in_array($operationDomain, $domains, true)
        ) {
            return EditionState::withheld(EditionState::MALFORMED, $version);
        }

        if (null !== $requestDomain && !hash_equals($requestDomain, $operationDomain)) {
            return EditionState::withheld(EditionState::DOMAIN_MISMATCH, $version);
        }

        $configured = $this->hosts->configured();

        if ([] === $configured) {
            return EditionState::withheld(EditionState::NO_CONFIGURED_DOMAIN, $version);
        }

        // The activation predicate: an exact set intersection. Never a suffix, wildcard, apex/www,
        // parent, sibling, alias or registrable-domain equivalence.
        $intersection = array_values(array_intersect($configured, $domains));

        if ([] === $intersection) {
            return EditionState::withheld(EditionState::DOMAIN_MISMATCH, $version);
        }

        $term     = $this->term($payload);
        $startsAt = \is_int($payload['license_starts_at'] ?? null) ? $payload['license_starts_at'] : null;

        if (\is_string($term)) {
            // An expired Pro record may still authorise the documented Free feature set, but only
            // when the vendor signed that permission into this exact record — never inferred or
            // extended locally, and never for a record that was never Pro in the first place.
            if (EditionState::EXPIRED === $term && $this->qualifiesForExpiredFallback($payload)) {
                return EditionState::granted(
                    (string) ($payload['license_package'] ?? ''),
                    $this->features($payload),
                    (int) $payload['license_expires_at'],
                    $startsAt,
                    $version,
                    $this->hosts->preferred($intersection),
                    $domains,
                    $maxDomains,
                    false,
                    true,
                    true,
                );
            }

            return EditionState::withheld($term, $version);
        }

        return EditionState::granted(
            (string) ($payload['license_package'] ?? ''),
            $this->features($payload),
            $term,
            $startsAt,
            $version,
            $this->hosts->preferred($intersection),
            $domains,
            $maxDomains,
            true === ($payload['license_lifetime'] ?? false),
            true === ($payload['free_available'] ?? false),
        );
    }

    /**
     * Whether an expired record qualifies for the signed Free fallback: only a Pro package, and only
     * when this exact record's signature covers `free_available = true`. A Free/Trial package that
     * itself expires has no further tier beneath it to fall back to.
     *
     * @param array<string, mixed> $payload
     */
    private function qualifiesForExpiredFallback(array $payload): bool
    {
        return 'pro' === (string) ($payload['license_package'] ?? '')
            && true === ($payload['free_available'] ?? false);
    }

    private function evaluateStored(): EditionState
    {
        if ($this->anchors->isEmpty()) {
            return EditionState::withheld(EditionState::NO_ANCHORS);
        }

        $raw = $this->store->readRecord();

        return null === $raw
            ? EditionState::withheld(EditionState::MISSING)
            : $this->evaluate($raw);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function authenticatedPayload(): ?array
    {
        $raw = $this->store->readRecord();

        return null === $raw ? null : $this->authenticate($raw);
    }

    /**
     * Parses and proves the record, returning its fields only when the signature holds.
     *
     * The record names no key — by design, so a rotation does not invalidate records issued under
     * the outgoing one — so every currently usable record-purpose anchor is tried.
     *
     * @return array<string, mixed>|null
     */
    private function authenticate(string $raw): ?array
    {
        try {
            $payload = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!\is_array($payload) || !\is_string($payload['signature'] ?? null)) {
            return null;
        }

        $signature = base64_decode($payload['signature'], true);

        if (false === $signature || \strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }

        try {
            $canonical = $this->canonicalForm->signedBytes($payload);
        } catch (\JsonException) {
            return null;
        }

        foreach ($this->anchors->usableFor(ReleaseAnchors::PURPOSE_RECORD) as $key) {
            if (sodium_crypto_sign_verify_detached($signature, $canonical, $key)) {
                return $payload;
            }
        }

        return null;
    }

    /**
     * The signed exact-host set, or null when it is not canonical.
     *
     * It must arrive already normalised, unique and lexicographically sorted. Repairing it here
     * would mean accepting a list the vendor did not sign in that shape, and sorting before
     * verification would hide a reordering attack entirely.
     *
     * @param array<string, mixed> $payload
     *
     * @return list<string>|null
     */
    private function signedHostSet(array $payload): ?array
    {
        $domains = $payload['license_domains'];

        if (!\is_array($domains) || !array_is_list($domains) || [] === $domains) {
            return null;
        }

        $previous = null;

        foreach ($domains as $entry) {
            if (!\is_string($entry) || str_contains($entry, '*')) {
                return null;
            }

            // Each entry must already be exactly what normalisation would produce, so no local
            // rewriting can turn one host into another.
            if ($this->hosts->normalize($entry) !== $entry) {
                return null;
            }

            if (null !== $previous && strcmp($entry, $previous) <= 0) {
                return null;
            }

            $previous = $entry;
        }

        /** @var list<string> $domains */
        return $domains;
    }

    /**
     * The expiry, or a withholding reason.
     *
     * A missing expiry counts as perpetual only when the record says so outright. Without that,
     * stripping the expiry from a term record would read as "never expires" — so the two cases are
     * deliberately not allowed to share one representation.
     *
     * @param array<string, mixed> $payload
     */
    private function term(array $payload): int|string|null
    {
        $now       = time();
        $startsAt  = $payload['license_starts_at'] ?? null;
        $expiresAt = $payload['license_expires_at'] ?? null;

        if (null !== $startsAt && (!\is_int($startsAt) || $startsAt > $now)) {
            return \is_int($startsAt) ? EditionState::NOT_STARTED : EditionState::MALFORMED;
        }

        if (null === $expiresAt) {
            return true === ($payload['license_lifetime'] ?? false) ? null : EditionState::MALFORMED;
        }

        if (!\is_int($expiresAt)) {
            return EditionState::MALFORMED;
        }

        return $expiresAt < $now ? EditionState::EXPIRED : $expiresAt;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    private function features(array $payload): array
    {
        return array_values(array_filter(
            (array) ($payload['license_features'] ?? []),
            static fn ($feature): bool => \is_string($feature),
        ));
    }
}

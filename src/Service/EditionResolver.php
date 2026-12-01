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
 *
 * Two outcomes are authentic, not one. A record that says this installation is *no longer*
 * entitled — what a domain transfer sends the host the licence moved away from — proves itself the
 * same way an issued one does, and is applied as an authoritative state rather than dismissed as a
 * verification failure. The signed withdrawal it leaves behind then outranks the record itself, so
 * restoring an older `record.json` from a backup cannot win the entitlement back.
 */
final class EditionResolver
{
    /** The two authoritative states the exchange contract defines, exactly as they are signed. */
    private const STATUS_VALID     = 'valid';
    private const STATUS_WITHDRAWN = 'revoked';

    /**
     * How long a record is assumed current when it carries no signed refresh deadline of its own.
     * Only decides *when to ask again*; it grants and withholds nothing.
     */
    private const REFRESH_INTERVAL_SECONDS = 86400;

    private ?EditionState $state = null;

    /** @var array<string, int> memoised withdrawal revisions, by licence key */
    private array $withdrawn = [];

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

    /** Forgets every memoised result; call after the stored state has been replaced. */
    public function reset(): void
    {
        $this->state     = null;
        $this->withdrawn = [];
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
        return $this->keyOf((string) $this->store->readRecord());
    }

    /**
     * The licence key inside a record whose signature verifies, or '' for anything else.
     *
     * Public because the withdrawal notices are held per licence, and only a proven record may say
     * which licence a set of bytes is about.
     */
    public function keyOf(string $raw): string
    {
        $payload = $this->authenticate($raw);

        return null === $payload ? '' : trim((string) ($payload['license_key'] ?? ''));
    }

    /**
     * The revision of the signed withdrawal held for one licence, or 0 when there is none.
     *
     * Re-proven on every read rather than believed because it is on disk: a notice that does not
     * verify, or that is about another licence, is ignored — so this floor can only ever be raised
     * by something the vendor actually signed.
     */
    public function withdrawalVersion(string $licenseKey): int
    {
        if ('' === $licenseKey) {
            return 0;
        }

        if (\array_key_exists($licenseKey, $this->withdrawn)) {
            return $this->withdrawn[$licenseKey];
        }

        $raw     = $this->store->readWithdrawal($licenseKey);
        $payload = null === $raw || $this->anchors->isEmpty() ? null : $this->authenticate($raw);
        $version = 0;

        if (null !== $payload
            && self::STATUS_WITHDRAWN === (string) ($payload['validation_status'] ?? '')
            && $licenseKey === trim((string) ($payload['license_key'] ?? ''))
        ) {
            $version = (int) ($payload['license_version'] ?? 0);
        }

        return $this->withdrawn[$licenseKey] = $version;
    }

    /**
     * When this installation should next ask the vendor, or null when there is nothing to ask about.
     *
     * The deadline is the vendor's, not this installation's: the signed
     * `license_refresh_required_at` when the record carries one, otherwise the signed time of the
     * verification that produced it plus the ordinary interval. Both sit inside the signature, so a
     * site owner cannot postpone a re-check by editing a file — which is precisely what using the
     * bookkeeping timestamp beside the record for this would allow.
     */
    public function refreshDueAt(): ?int
    {
        $payload = $this->authenticatedPayload();

        if (null === $payload) {
            return null;
        }

        $required = $payload['license_refresh_required_at'] ?? null;

        if (\is_int($required)) {
            return $required;
        }

        $verifiedAt = $payload['license_verified_at'] ?? null;

        // A record with no usable timestamp is overdue by definition.
        return \is_int($verifiedAt) ? $verifiedAt + self::REFRESH_INTERVAL_SECONDS : 0;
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
        $status  = (string) ($payload['validation_status'] ?? '');
        $key     = trim((string) ($payload['license_key'] ?? ''));

        if ($version < 1 || '' === $key) {
            return EditionState::withheld(EditionState::MALFORMED, $version);
        }

        // Packet authenticity and entitlement outcome are two different questions, and this is where
        // they part company. A record can be unquestionably ours and still say that this host is no
        // longer authorised; that is an authoritative state, not a failed check.
        if (self::STATUS_WITHDRAWN === $status) {
            return $this->evaluateWithdrawal($payload, $version, $requestDomain);
        }

        if (self::STATUS_VALID !== $status) {
            return EditionState::withheld(EditionState::MALFORMED, $version);
        }

        // A signed withdrawal of this same licence, at this or a higher revision, outranks whatever
        // the record claims. This is the check that makes restoring an older — genuinely valid —
        // record from a backup pointless.
        if ($this->withdrawalVersion($key) >= $version) {
            return EditionState::withheld(EditionState::SUPERSEDED, $version);
        }

        // The vendor's own re-verification lease, when the record carries one. Past its grace cutoff
        // nothing here can be assumed current any more — a licence may have been withdrawn while
        // this installation was unreachable — so it stops rather than running on indefinitely.
        $graceUntil = $this->leaseCutoff($payload);

        if (false === $graceUntil) {
            return EditionState::withheld(EditionState::MALFORMED, $version);
        }

        if (null !== $graceUntil && $graceUntil < time()) {
            return EditionState::withheld(EditionState::LEASE_EXPIRED, $version);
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
                    $this->isDemo($payload),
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
            isDemo: $this->isDemo($payload),
        );
    }

    /**
     * The signed demo marker, carried through for display only.
     *
     * The vendor writes it only when the licence is a demo, and then only as `true`; a non-demo
     * record simply does not carry the key, and neither does the free package a lapsed paid licence
     * is re-issued on. So absence is "not a demo", permanently — nothing is required, nothing is
     * rejected for carrying it or for lacking it, and anything that is not boolean `true` reads as
     * false. A demo is a time-limited Pro: this changes no tier, no term and no entitlement.
     *
     * @param array<string, mixed> $payload
     */
    private function isDemo(array $payload): bool
    {
        return true === ($payload['license_is_demo'] ?? false);
    }

    /**
     * An authentic withdrawal: the vendor stating that this host no longer holds the licence.
     *
     * Nothing is granted, so every feature boundary closes on `valid` alone — but the state is
     * accepted, stored and reported, which is what a domain transfer depends on.
     *
     * @param array<string, mixed> $payload
     */
    private function evaluateWithdrawal(array $payload, int $version, ?string $requestDomain): EditionState
    {
        // The set the licence authorises *now*, which may legitimately be empty: releasing the last
        // domain leaves nothing behind. An issued record may never be empty; this one may.
        $domains = $this->signedHostSet($payload, true);

        if (null === $domains) {
            return EditionState::withheld(EditionState::MALFORMED, $version);
        }

        $target = $this->hosts->normalize((string) ($payload['license_domain'] ?? ''));

        if (null === $target || $target !== (string) $payload['license_domain']) {
            return EditionState::withheld(EditionState::MALFORMED, $version);
        }

        // Exactly the inverse of the rule an issued record must satisfy, and the vendor signs it that
        // way round on purpose: a withdrawal still listing its own target as authorised would be
        // telling an installation to stop for a domain it is entitled to.
        if (\in_array($target, $domains, true)) {
            return EditionState::withheld(EditionState::MALFORMED, $version);
        }

        // Delivered rather than read from disk: it must name the host it was delivered to, and that
        // host must be one this installation actually answers for. Refusing otherwise is what lets
        // the vendor discover which of `example.com` / `www.example.com` an installation serves.
        if (null !== $requestDomain
            && (!hash_equals($requestDomain, $target) || !\in_array($target, $this->hosts->configured(), true))
        ) {
            return EditionState::withheld(EditionState::DOMAIN_MISMATCH, $version);
        }

        return EditionState::withdrawn(
            $version,
            (string) ($payload['license_package'] ?? ''),
            $target,
            $domains,
        );
    }

    /**
     * The moment the record's signed grace period ends: null when it carries no lease at all, and
     * false when it carries one that cannot be read — which fails closed, like every other field
     * that is present but unusable.
     *
     * @param array<string, mixed> $payload
     */
    private function leaseCutoff(array $payload): int|false|null
    {
        $graceUntil = $payload['license_grace_until'] ?? null;

        if (null === $graceUntil) {
            return null;
        }

        return \is_int($graceUntil) && $graceUntil > 0 ? $graceUntil : false;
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

        if (null === $raw) {
            return EditionState::withheld(EditionState::MISSING);
        }

        $state = $this->evaluate($raw);

        if (EditionState::SUPERSEDED !== $state->reason) {
            return $state;
        }

        // The withdrawal is the newer authority, so report what it says rather than what the record
        // it overrules says. It also names the domains the licence is authorised for now, which is
        // the one fact an administrator wondering where it went actually needs.
        $notice    = $this->store->readWithdrawal($this->keyOf($raw));
        $withdrawn = null === $notice ? null : $this->evaluate($notice);

        return null !== $withdrawn && EditionState::WITHDRAWN === $withdrawn->reason ? $withdrawn : $state;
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
     * `$allowEmpty` is for a withdrawal only, where an empty set is the truthful statement that the
     * licence's last domain was released. An issued record with no authorised host would be a
     * contradiction and stays refused.
     *
     * @param array<string, mixed> $payload
     *
     * @return list<string>|null
     */
    private function signedHostSet(array $payload, bool $allowEmpty = false): ?array
    {
        $domains = $payload['license_domains'] ?? null;

        if (!\is_array($domains) || !array_is_list($domains) || ([] === $domains && !$allowEmpty)) {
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

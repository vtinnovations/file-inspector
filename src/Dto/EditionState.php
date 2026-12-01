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
 * The outcome of judging the stored record, entirely offline, against this installation's trusted
 * domain inventory.
 *
 * Immutable on purpose: it is shared input for every feature boundary, never a switch any of them
 * can flip. `reason` is a machine code for messaging and safe operational logging — never shown raw.
 */
final readonly class EditionState
{
    public const OK = 'ok';

    /** This build holds no usable verification anchor, so nothing can be judged at all. */
    public const NO_ANCHORS = 'signing_key_store_empty';

    /** Nothing stored yet. */
    public const MISSING = 'missing';

    /** Unparseable, wrong schema, or structurally out of contract. */
    public const MALFORMED = 'malformed';

    public const BAD_SIGNATURE = 'bad_signature';
    public const WRONG_PRODUCT = 'wrong_product';

    /** Authentic, but issued before the multi-domain fields existed: an update is required. */
    public const REFRESH_REQUIRED = 'refresh_required';

    /**
     * The vendor has signed that this installation no longer holds the record — what a domain
     * transfer sends to the host the licence moved away from.
     *
     * Authentic and authoritative, not a verification failure: the packet proved itself, and what it
     * proves is that nothing is unlocked here any more.
     */
    public const WITHDRAWN = 'withdrawn';

    /**
     * The record is genuine but has been overtaken by a signed withdrawal of the same licence at the
     * same or a higher revision — which is what restoring an older `record.json` from a backup looks
     * like from here.
     */
    public const SUPERSEDED = 'superseded';

    /**
     * The record's own signed re-verification deadline and its grace period have both passed, so
     * what it says can no longer be assumed to be current.
     */
    public const LEASE_EXPIRED = 'lease_expired';

    /** This installation has no configured domain a record could be matched against. */
    public const NO_CONFIGURED_DOMAIN = 'no_configured_domain';

    /** Authentic, but none of its bound hosts is configured here. */
    public const DOMAIN_MISMATCH = 'domain_mismatch';

    public const NOT_STARTED = 'not_started';
    public const EXPIRED     = 'expired';

    /**
     * @param list<string> $features
     * @param list<string> $boundDomains the signed exact-host set, in the order it was signed
     */
    private function __construct(
        public bool $valid,
        public string $reason,
        public string $tier = '',
        public string $package = '',
        public array $features = [],
        public ?int $expiresAt = null,
        public ?int $startsAt = null,
        public int $version = 0,
        public string $matchedDomain = '',
        public array $boundDomains = [],
        public int $maxDomains = 0,
        public bool $lifetime = false,
        public bool $freeAvailable = false,
        public bool $expiredFallback = false,
        public bool $isDemo = false,
    ) {
    }

    /**
     * The contract carries no tier field — only the package code — so the free/paid split is derived
     * here, in one place, rather than at each call site.
     *
     * `$expiredFallback` marks the one exception: a Pro record whose term has passed but whose
     * signed `free_available` authorises the documented Free feature set to stay unlocked. The
     * original `$package` ("pro") is kept for display so an administrator can see what lapsed, while
     * the tier is forced to `free` so paid capabilities stay locked.
     *
     * `$isDemo` is the signed demo marker, and display is the only thing it is for: a demo is a
     * time-limited Pro, so the package code it arrives on is the paid one and the tier stays `paid`.
     * Nothing here, and nothing in the entitlement boundaries, may branch on it.
     *
     * @param list<string> $features
     * @param list<string> $boundDomains
     */
    public static function granted(
        string $package,
        array $features,
        ?int $expiresAt,
        ?int $startsAt,
        int $version,
        string $matchedDomain,
        array $boundDomains,
        int $maxDomains,
        bool $lifetime,
        bool $freeAvailable,
        bool $expiredFallback = false,
        bool $isDemo = false,
    ): self {
        return new self(
            true,
            self::OK,
            $expiredFallback || 'free' === $package ? 'free' : 'paid',
            $package,
            $features,
            $expiresAt,
            $startsAt,
            $version,
            $matchedDomain,
            $boundDomains,
            $maxDomains,
            $lifetime,
            $freeAvailable,
            $expiredFallback,
            $isDemo,
        );
    }

    /**
     * An authentic signed withdrawal: the vendor states that this host is no longer authorised.
     *
     * Nothing is granted, so every feature boundary closes on `valid` alone. `boundDomains` carries
     * the set the licence authorises *now* — the domains it moved to, which is what the settings
     * section shows an administrator looking for it — and `matchedDomain` the host it left.
     *
     * @param list<string> $boundDomains
     */
    public static function withdrawn(int $version, string $package, string $matchedDomain, array $boundDomains): self
    {
        return new self(
            false,
            self::WITHDRAWN,
            package: $package,
            version: $version,
            matchedDomain: $matchedDomain,
            boundDomains: $boundDomains,
        );
    }

    /**
     * Withheld. `version` is carried through when the record was authentic but not usable here, so
     * rollback protection still has a floor to compare against.
     */
    public static function withheld(string $reason, int $version = 0): self
    {
        return new self(false, $reason, version: $version);
    }

    public function isFree(): bool
    {
        return 'free' === $this->tier;
    }

    public function isPaid(): bool
    {
        return 'paid' === $this->tier;
    }

    public function hasFeature(string $feature): bool
    {
        return \in_array($feature, $this->features, true);
    }
}

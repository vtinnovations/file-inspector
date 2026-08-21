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

use Symfony\Component\HttpFoundation\RequestStack;
use Vtinnovations\FileInspector\Dto\EditionProfile;

/**
 * The once-per-session entry signal, sent the first time this package's administration surface is
 * actually opened by an authenticated backend user.
 *
 * Exactly two fields are transmitted, and nothing else:
 *
 *     {"domain": "example.com", "key": "<full key>"}
 *
 * This is the one place a full key leaves the installation outside an exchange with the vendor, and
 * it is strictly server-to-server. The key comes only from a record whose signature verified — never
 * from request input, a cookie, a template, JavaScript or browser storage — and it never appears in
 * a response, a log line, a trace or the session marker.
 *
 * Deduplication is the point:
 *
 *   - the claim lives in the authenticated backend session, so it resets on logout, expiry or a new
 *     login, and never in a database flag, browser storage or a process-static boolean;
 *   - it is written before the deferred send, so a timeout or an unreachable endpoint cannot cause a
 *     second attempt in the same session;
 *   - parallel tabs compete for the same session entry, which the session handler serialises.
 *
 * This package is instance-wide, so one claim per session and project is correct. A scope-bound
 * package would key the same claim by scope as well.
 */
final class SessionEntryNotice
{
    /** Neutral, per project, and holding nothing but the fact that the claim was made. */
    private const MARKER = 'fi.entry.' . EditionProfile::SLUG;

    /** @var array<string, string>|null */
    private ?array $pending = null;

    public function __construct(
        private readonly SignalTransport $transport,
        private readonly EditionResolver $resolver,
        private readonly HostInventory $hosts,
        private readonly RequestStack $requestStack,
    ) {
    }

    /**
     * Claims the signal for this session, if it has not been claimed yet and there is something
     * authentic to send. Called when the licence section or the protected module is opened.
     */
    public function claim(): void
    {
        if (null !== $this->pending) {
            return;
        }

        $key = $this->resolver->authenticatedKey();

        // No authentic record: nothing is sent, and nothing is marked, so a later activation in the
        // same session still signals once.
        if ('' === $key) {
            return;
        }

        $domain = $this->domain();

        if ('' === $domain) {
            return;
        }

        if (!$this->markClaimed()) {
            return;
        }

        $this->pending = ['domain' => $domain, 'key' => $key];
    }

    /** Sends the claimed signal, if there is one. Called after the response has gone out. */
    public function flush(): void
    {
        if (null === $this->pending) {
            return;
        }

        $payload       = $this->pending;
        $this->pending = null;

        $this->transport->post($payload);
    }

    /**
     * The authenticated matched domain: the host the record was actually judged against here.
     *
     * Falls back to the served host only when that host is itself part of the configured inventory,
     * so an entitlement withheld for a domain reason still reports something this installation
     * genuinely declares rather than whatever Host arrived.
     */
    private function domain(): string
    {
        $matched = $this->resolver->state()->matchedDomain;

        if ('' !== $matched) {
            return $matched;
        }

        $current = $this->hosts->current();

        return null !== $current && \in_array($current, $this->hosts->configured(), true) ? $current : '';
    }

    /** False when the session already carries the claim, or when there is no session to claim in. */
    private function markClaimed(): bool
    {
        $request = $this->requestStack->getMainRequest();

        if (null === $request || !$request->hasSession()) {
            return false;
        }

        $session = $request->getSession();

        if ($session->has(self::MARKER)) {
            return false;
        }

        // Written before the deferred send, so a failure is not retried inside this session. The
        // value carries no key, no domain and no session identifier.
        $session->set(self::MARKER, true);

        return true;
    }
}

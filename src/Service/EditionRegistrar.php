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

use Vtinnovations\FileInspector\Repository\EditionNotes;
use Vtinnovations\FileInspector\Repository\EditionRecordStore;
use Vtinnovations\FileInspector\Repository\ExchangeJournal;

/**
 * Everything that can change the stored record: activation, administrator refresh, removal, and the
 * vendor-initiated delivery.
 *
 * All of them run the same chain, and the order is the whole point — fetch or receive, prove the
 * delivery, prove the terms, prove they hold *here*, and only then write:
 *
 *   VendorExchange       → talks to the vendor, judges nothing
 *   SealedPackageReader  → seal signature, then exact-byte MD5; returns the bytes to store
 *   EditionResolver      → record signature, product, schema, host set, term
 *   EditionRecordStore   → atomic activation of those exact bytes and their seal, with rollback
 *
 * A failure at any step leaves the installed record untouched. The one exception is an authenticated
 * denial, which clears it — that is the vendor saying this installation is no longer entitled, which
 * is a different thing from being unable to ask.
 */
final class EditionRegistrar
{
    /** Activated or refreshed. `tier` says which tier resulted. */
    public const OK = 'ok';

    /** No key entered and none stored. */
    public const NO_KEY = 'no_key';

    /** This installation declares no domain a record could be matched against. */
    public const NO_DOMAIN = 'no_domain';

    /** This build ships no verification material, so nothing can be judged. */
    public const NO_ANCHORS = 'no_anchors';

    /** Could not reach or read the vendor. The installed record is kept. */
    public const UNAVAILABLE = 'unavailable';

    /** The vendor answered and refused. Any installed record is cleared. */
    public const DENIED = 'denied';

    /** The vendor answered, but the packet did not hold up here. The installed record is kept. */
    public const REJECTED = 'rejected';

    /** Everything verified, but the record could not be activated on disk. */
    public const STORE_FAILED = 'store_failed';

    public function __construct(
        private readonly VendorExchange $exchange,
        private readonly SealedPackageReader $reader,
        private readonly EditionResolver $resolver,
        private readonly EditionRecordStore $store,
        private readonly EditionNotes $notes,
        private readonly ExchangeJournal $journal,
        private readonly HostInventory $hosts,
        private readonly ReleaseAnchors $anchors,
    ) {
    }

    /**
     * First activation with a newly entered key.
     *
     * @return array{status: string, tier: string}
     */
    public function activate(string $key): array
    {
        $key = trim($key);

        if ('' === $key) {
            return $this->result(self::NO_KEY);
        }

        return $this->fetch($key, VendorExchange::ACTION_ACTIVATE);
    }

    /**
     * Administrator refresh: re-ask with the stored key, or with a replacement the administrator
     * typed, sending the version currently held so the vendor can see what is running here.
     *
     * @return array{status: string, tier: string}
     */
    public function refresh(string $replacementKey = ''): array
    {
        $replacementKey = trim($replacementKey);
        $key            = '' !== $replacementKey ? $replacementKey : $this->resolver->authenticatedKey();

        if ('' === $key) {
            return $this->result(self::NO_KEY);
        }

        return $this->fetch($key, VendorExchange::ACTION_REFRESH, $this->resolver->authenticatedVersion());
    }

    /** Removes the record, its seal and the bookkeeping beside it. */
    public function remove(): void
    {
        $this->store->clear();
        $this->notes->clear();
        $this->resolver->reset();
    }

    /**
     * Applies an already authenticated vendor delivery.
     *
     * The caller has proven the request; this proves the package, and refuses anything that is not
     * strictly newer than what is installed. An older revision is refused even when it is genuinely
     * signed — replaying yesterday's record is exactly how a downgrade would be staged.
     *
     * @param array<string, mixed> $data
     *
     * @return array{status: string, code: int, version: int}
     */
    public function applyDelivery(array $data, string $requestId, string $nonce, string $bodyHash): array
    {
        $installed = $this->resolver->authenticatedVersion();
        $domain    = $this->hosts->normalize((string) ($data['domain'] ?? ''));

        if (null === $domain) {
            return ['status' => 'unauthorized', 'code' => 401, 'version' => $installed];
        }

        $bytes = $this->reader->open(
            (string) ($data['license_payload_b64'] ?? ''),
            \is_array($data['integrity'] ?? null) ? $data['integrity'] : [],
        );

        if (null === $bytes) {
            return ['status' => 'unauthorized', 'code' => 401, 'version' => $installed];
        }

        $state = $this->resolver->evaluate($bytes, $domain);

        if (!$state->valid) {
            return ['status' => 'unauthorized', 'code' => 401, 'version' => $installed];
        }

        if ($state->version <= $installed) {
            return ['status' => 'rejected', 'code' => 409, 'version' => $installed];
        }

        if (!$this->activateBytes($bytes, $data['integrity'] ?? null, $domain)) {
            return ['status' => 'error', 'code' => 500, 'version' => $installed];
        }

        $this->notes->recordVerification($state->package);
        $this->journal->remember($requestId, $nonce, $bodyHash, $state->version);

        return ['status' => 'updated', 'code' => 200, 'version' => $state->version];
    }

    /**
     * @return array{status: string, tier: string}
     */
    private function fetch(string $key, string $action, int $currentVersion = 0): array
    {
        if ($this->anchors->isEmpty()) {
            return $this->result(self::NO_ANCHORS);
        }

        $domain = $this->hosts->verificationDomain();

        // Asking with a host this installation does not declare would only earn a refusal; saying so
        // here tells the administrator the actual problem — no domain is configured on any root page.
        if (null === $domain) {
            return $this->result(self::NO_DOMAIN);
        }

        $response = $this->exchange->exchange($key, $domain, $action, $currentVersion ?: null);

        if (VendorExchange::DENIED === $response['category']) {
            // The vendor answered and said no. Drop the record it no longer backs.
            $this->remove();

            return $this->result(self::DENIED);
        }

        if (VendorExchange::OK !== $response['category']) {
            // Could not ask. Keep whatever is installed — an outage must not lock a paying customer
            // out of their own backend.
            return $this->result(self::UNAVAILABLE);
        }

        $bytes = $this->reader->open($response['payload_b64'], $response['seal']);

        if (null === $bytes) {
            return $this->result(self::REJECTED);
        }

        // Judged against the domain that was asked for, before it is written: a record that would
        // not pass on the next request must never replace one that does.
        $state = $this->resolver->evaluate($bytes, $domain);

        if (!$state->valid) {
            return $this->result(self::REJECTED);
        }

        // A refresh may keep the version (nothing changed) but must never move it backwards.
        if ($state->version < $currentVersion) {
            return $this->result(self::REJECTED);
        }

        if (!$this->activateBytes($bytes, $response['seal'], $domain)) {
            return $this->result(self::STORE_FAILED);
        }

        $this->notes->recordVerification($state->package);

        return $this->result(self::OK, $state->tier);
    }

    /**
     * @param array<string, mixed>|mixed $seal
     */
    private function activateBytes(string $bytes, mixed $seal, string $domain): bool
    {
        $applied = $this->store->replace(
            $bytes,
            \is_array($seal) && [] !== $seal ? $seal : null,
            // Re-judged from what actually landed on disk, both before and after activation. The
            // store rolls back to the previous pair if this ever says no.
            fn (string $candidate): bool => $this->resolver->evaluate($candidate, $domain)->valid,
        );

        // Whatever happened, the memoised result describes the previous file.
        $this->resolver->reset();

        return $applied;
    }

    /**
     * @return array{status: string, tier: string}
     */
    private function result(string $status, string $tier = ''): array
    {
        if (self::OK !== $status && self::NO_KEY !== $status) {
            // A failed attempt must not leave a "recently verified" mark behind, or the background
            // re-check would wait a day before trying again.
            $this->notes->invalidate();
        }

        return ['status' => $status, 'tier' => $tier];
    }
}

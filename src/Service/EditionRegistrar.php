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

use Vtinnovations\FileInspector\Dto\EditionState;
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
 *
 * A delivery may also carry the opposite of an entitlement. A signed withdrawal — what a domain
 * transfer sends the host the licence moved away from — is a successful update, not a rejected
 * packet: it is proven the same way, stored as the floor every later record is measured against, and
 * acknowledged, so the vendor knows the old installation has given the licence up.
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

    /** The shortest gap between two unattended attempts, so an outage cannot become a flood. */
    private const MIN_ATTEMPT_GAP_SECONDS = 3600;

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
     * Applies an already authenticated vendor delivery, whichever way it points.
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

        // Authentic, and what it authentically says is that this host no longer holds the licence.
        if (EditionState::WITHDRAWN === $state->reason) {
            return $this->applyWithdrawal($bytes, $state, $installed, $requestId, $nonce, $bodyHash);
        }

        // Genuinely signed, but already overtaken by a withdrawal of the same licence: a rollback
        // attempt rather than an unauthenticated one, and answered as the conflict it is.
        if (EditionState::SUPERSEDED === $state->reason) {
            return ['status' => 'rejected', 'code' => 409, 'version' => $installed];
        }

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
     * Re-asks the vendor when the record's own signed deadline says it is time, and not otherwise.
     *
     * Two clocks, and both have to agree. The deadline comes from inside the signature, so it cannot
     * be postponed by editing anything on this installation; the attempt timestamp beside the record
     * is only a throttle, so an outage costs one request an hour rather than one per page.
     *
     * @return bool whether the vendor was actually asked
     */
    public function refreshIfDue(): bool
    {
        $reason = $this->resolver->state()->reason;

        // Never unasked, once the vendor has withdrawn the licence from this host. Asking again
        // would mean this installation quietly re-acquiring a licence it has just been told it may
        // not run — and on a licence with a spare slot it would succeed, which would undo the whole
        // point of being told. Only the vendor pushing a newer state, or an administrator pressing
        // "Update Licence" here, may reinstate it.
        if (EditionState::WITHDRAWN === $reason || EditionState::SUPERSEDED === $reason) {
            return false;
        }

        $dueAt = $this->resolver->refreshDueAt();

        if (null === $dueAt || time() < $dueAt || !$this->notes->mayAttempt(self::MIN_ATTEMPT_GAP_SECONDS)) {
            return false;
        }

        // Recorded before the attempt, not after it: a request that dies mid-flight must still count,
        // or a permanent failure would be retried on every single request.
        $this->notes->recordAttempt();
        $this->refresh();

        return true;
    }

    /**
     * Stores a signed withdrawal and stands the entitlement down.
     *
     * The notice is kept beside the record rather than in place of it, addressed to the licence it
     * concerns. That is what makes it a floor: the record it overrules stays readable, an older one
     * restored from a backup is measured against the same notice, and a withdrawal of some *other*
     * licence — a host that changed hands, say — cannot destroy a record this installation is
     * legitimately running.
     *
     * @return array{status: string, code: int, version: int}
     */
    private function applyWithdrawal(
        string $bytes,
        EditionState $state,
        int $installed,
        string $requestId,
        string $nonce,
        string $bodyHash,
    ): array {
        $key   = $this->resolver->keyOf($bytes);
        $floor = $this->resolver->withdrawalVersion($key);

        // What this installation already holds for this licence — the notice outranks the record it
        // withdrew, so a replay must be measured against the higher of the two, not against the
        // record alone.
        $held = max($installed, $floor);

        // Strictly newer than any withdrawal already held for this licence, and never behind the
        // record it withdraws: a replayed older notice must not reopen a settled question.
        if ('' === $key
            || $state->version <= $floor
            || ($state->version < $installed && $key === $this->resolver->authenticatedKey())
        ) {
            return ['status' => 'rejected', 'code' => 409, 'version' => $held];
        }

        if (!$this->store->writeWithdrawal($key, $bytes)) {
            return ['status' => 'error', 'code' => 500, 'version' => $held];
        }

        $this->resolver->reset();

        // The vendor has just spoken, so this is a verification like any other — recorded with no
        // package, because there is no longer one to remember.
        $this->notes->recordVerification('');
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

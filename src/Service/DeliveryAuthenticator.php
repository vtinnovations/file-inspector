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

use Symfony\Component\HttpFoundation\Request;
use Vtinnovations\FileInspector\Dto\EditionProfile;
use Vtinnovations\FileInspector\Repository\ExchangeJournal;

/**
 * Proves that an inbound delivery really came from the vendor.
 *
 * This installation has no session with the vendor, so the request must prove itself. The signatures
 * inside the body prove the *payload* is genuine; this one proves the *delivery* is — that this
 * exact body was addressed to this exact endpoint, at this time, once.
 *
 * A claimed origin proves nothing here: Origin, Referer, User-Agent and source address are all
 * caller-controlled, so none of them is consulted. The signed message is `vt-one/request-sig-v1`
 * and MUST stay byte-for-byte identical to the signing side:
 *
 *     POST
 *     /rest/api/v1/file-inspector-license-updater
 *     <X-VT-Request-ID>
 *     <X-VT-Timestamp>
 *     <X-VT-Nonce>
 *     <lowercase hex SHA-256 of the exact request body bytes>
 *
 * `X-VT-Key-ID` selects the key and is deliberately not one of the signed lines — which is why the
 * duplicated metadata in the headers and the body must still agree exactly.
 */
final class DeliveryAuthenticator
{
    /** Wide enough for ordinary clock drift, narrow enough that a captured request stops working. */
    public const MAX_CLOCK_SKEW_SECONDS = 300;

    /** Authenticated and new: apply it. */
    public const OK = 'ok';

    /** The same id and the same authenticated body as before: answer, do not reapply. */
    public const REPEAT = 'repeat';

    /** Everything else. The caller must not say which check failed. */
    public const REJECT = 'reject';

    public function __construct(
        private readonly ReleaseAnchors $anchors,
        private readonly ExchangeJournal $journal,
    ) {
    }

    /**
     * @param string $body the raw body exactly as received — never a re-encode
     *
     * @return array{status: string, data: array<string, mixed>, request_id: string, nonce: string,
     *               body_hash: string, version: int}
     */
    public function authenticate(Request $request, string $body): array
    {
        $requestId = (string) $request->headers->get('X-VT-Request-ID', '');
        $timestamp = (string) $request->headers->get('X-VT-Timestamp', '');
        $nonce     = (string) $request->headers->get('X-VT-Nonce', '');
        $keyId     = (string) $request->headers->get('X-VT-Key-ID', '');
        $signature = (string) $request->headers->get('X-VT-Signature', '');

        if ('' === $requestId || '' === $nonce || '' === $timestamp) {
            return $this->reject();
        }

        if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::MAX_CLOCK_SKEW_SECONDS) {
            return $this->reject();
        }

        // Signature before parsing: an unauthenticated body is not worth decoding, and checking it
        // first keeps the cost of an unsigned flood to one hash.
        if (!$this->signatureHolds($request, $body, $requestId, $timestamp, $nonce, $keyId, $signature)) {
            return $this->reject();
        }

        $data = json_decode($body, true, 32);

        if (!\is_array($data)) {
            return $this->reject();
        }

        if ('license_update' !== (string) ($data['action'] ?? '')) {
            return $this->reject();
        }

        if (EditionProfile::SLUG !== (string) ($data['project_slug'] ?? '')
            || EditionProfile::PRODUCT_ID !== (string) ($data['product_id'] ?? '')
        ) {
            return $this->reject();
        }

        // The signed headers and the duplicated body fields must agree, or the journal could be
        // poisoned with one identity while a different one is applied.
        if (!hash_equals($requestId, (string) ($data['request_id'] ?? ''))
            || !hash_equals($nonce, (string) ($data['nonce'] ?? ''))
            || !hash_equals($timestamp, (string) ($data['timestamp'] ?? ''))
        ) {
            return $this->reject();
        }

        $bodyHash = hash('sha256', $body);
        $seen     = $this->journal->find($requestId);

        if (null !== $seen) {
            // Same id, same authenticated body: a retry, and idempotent. Same id, different body: an
            // attempt to reuse an accepted identity for new content.
            return hash_equals($seen['body'], $bodyHash)
                ? $this->result(self::REPEAT, $requestId, $nonce, $bodyHash, [], $seen['version'])
                : $this->reject();
        }

        if ($this->journal->nonceSpent($nonce)) {
            return $this->reject();
        }

        return $this->result(self::OK, $requestId, $nonce, $bodyHash, $data);
    }

    /**
     * The exact bytes that were signed. Public because it is the contract with the vendor, and
     * because that makes it testable as one.
     */
    public function signedMessage(string $method, string $path, string $requestId, string $timestamp, string $nonce, string $body): string
    {
        return implode("\n", [
            strtoupper($method),
            $path,
            $requestId,
            $timestamp,
            $nonce,
            hash('sha256', $body),
        ]);
    }

    private function signatureHolds(
        Request $request,
        string $body,
        string $requestId,
        string $timestamp,
        string $nonce,
        string $keyId,
        string $signatureB64,
    ): bool {
        $signature = base64_decode($signatureB64, true);

        if (false === $signature || \strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        $key = $this->anchors->find($keyId, 'ed25519', ReleaseAnchors::PURPOSE_REQUEST);

        if (null === $key) {
            return false;
        }

        return sodium_crypto_sign_verify_detached(
            $signature,
            $this->signedMessage($request->getMethod(), $request->getPathInfo(), $requestId, $timestamp, $nonce, $body),
            $key,
        );
    }

    /**
     * @return array{status: string, data: array<string, mixed>, request_id: string, nonce: string,
     *               body_hash: string, version: int}
     */
    private function reject(): array
    {
        return $this->result(self::REJECT, '', '', '', []);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{status: string, data: array<string, mixed>, request_id: string, nonce: string,
     *               body_hash: string, version: int}
     */
    private function result(string $status, string $requestId, string $nonce, string $bodyHash, array $data, int $version = 0): array
    {
        return [
            'status'     => $status,
            'data'       => $data,
            'request_id' => $requestId,
            'nonce'      => $nonce,
            'body_hash'  => $bodyHash,
            'version'    => $version,
        ];
    }
}

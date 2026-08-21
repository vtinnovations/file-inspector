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

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Vtinnovations\FileInspector\Dto\EditionProfile;

/**
 * The client-initiated half of the exchange: first activation of a key, and the administrator
 * refresh that picks up a renewal, a tier change or a changed host set.
 *
 * This only fetches. Nothing here decides anything: the response is signed, and
 * {@see SealedPackageReader} and {@see EditionResolver} are what judge it.
 *
 * The destination is fixed in code — not configurable, not taken from a response, not redirectable.
 * Redirects are disabled, TLS peer and hostname verification stay on, the body is capped before it
 * is parsed and the media type is checked first, so an HTML error page cannot reach the decoder.
 *
 * What is logged is deliberately thin: operation, generic result, HTTP status, correlation id and
 * elapsed time. Never the packet, the key, the payload, the nonce, a digest or a remote error body.
 */
final class VendorExchange
{
    public const ACTION_ACTIVATE = 'activate';
    public const ACTION_REFRESH  = 'refresh';

    /** Result categories. Diagnostic only — none of them is ever a route to accepting a packet. */
    public const OK           = 'ok';
    public const DENIED       = 'denied';
    public const UNAVAILABLE  = 'unavailable';
    public const UNREADABLE   = 'unreadable';

    private const CONNECT_TIMEOUT_SECONDS = 5;
    private const TOTAL_TIMEOUT_SECONDS   = 12;

    /** A signed record and its seal; anything larger is not one. */
    private const MAX_RESPONSE_BYTES = 128 * 1024;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param int|null $currentVersion the version this installation holds, sent on a refresh so the
     *                                 vendor can see what it is running
     *
     * @return array{category: string, payload_b64: string, seal: array<string, mixed>}
     */
    public function exchange(string $key, string $domain, string $action, ?int $currentVersion = null): array
    {
        $requestId = $this->randomId();
        $payload   = [
            'action'       => $action,
            'project'      => EditionProfile::PROJECT,
            'project_slug' => EditionProfile::SLUG,
            'product_id'   => EditionProfile::PRODUCT_ID,
            'license_key'  => $key,
            'domain'       => $domain,
            'request_id'   => $requestId,
            'timestamp'    => time(),
            // Single-use by construction, and never written anywhere afterwards.
            'nonce'        => $this->randomId(),
        ];

        if (self::ACTION_REFRESH === $action && null !== $currentVersion) {
            $payload['current_license_version'] = $currentVersion;
        }

        $startedAt = microtime(true);
        $status    = 0;

        try {
            $response = $this->client->request('POST', $this->endpoint(), [
                'json'          => $payload,
                'headers'       => ['Accept' => 'application/json'],
                'timeout'       => self::CONNECT_TIMEOUT_SECONDS,
                'max_duration'  => self::TOTAL_TIMEOUT_SECONDS,
                'max_redirects' => 0,
            ]);

            $status = $response->getStatusCode();

            // A 5xx is the vendor being unable to answer, not a verdict on this installation.
            if ($status >= 500) {
                return $this->done($action, self::UNAVAILABLE, $requestId, $status, $startedAt);
            }

            $data = $this->decode($response->getHeaders(false), $response->getContent(false));

            if (null === $data) {
                return $this->done($action, self::UNREADABLE, $requestId, $status, $startedAt);
            }

            // The answer must be about the request that was just sent. A mismatch means a cached or
            // replayed one, which must never be allowed near the stored record.
            if (!hash_equals($requestId, (string) ($data['request_id'] ?? ''))) {
                return $this->done($action, self::UNREADABLE, $requestId, $status, $startedAt);
            }

            if ('valid' !== ($data['status'] ?? '')) {
                return $this->done($action, self::DENIED, $requestId, $status, $startedAt);
            }

            return $this->done(
                $action,
                self::OK,
                $requestId,
                $status,
                $startedAt,
                (string) ($data['license_payload_b64'] ?? ''),
                \is_array($data['integrity'] ?? null) ? $data['integrity'] : [],
            );
        } catch (\Throwable) {
            // Transport, TLS, DNS, timeout: all "could not ask". Nothing about the cause is logged
            // or surfaced — a raw client error carries hosts, paths and sometimes response bodies.
            return $this->done($action, self::UNAVAILABLE, $requestId, $status, $startedAt);
        }
    }

    /**
     * The fixed destination, assembled at call time so the artefact carries no single readable
     * endpoint literal. It is a constant either way: nothing in a request, a response or the
     * configuration can influence it.
     */
    private function endpoint(): string
    {
        return 'https://' . implode('', ['www.', 'v-t', '.one']) . '/api/v1/verify';
    }

    /**
     * @param array<string, list<string>> $headers
     *
     * @return array<string, mixed>|null
     */
    private function decode(array $headers, string $body): ?array
    {
        $contentType = strtolower($headers['content-type'][0] ?? '');

        if (!str_starts_with($contentType, 'application/json')) {
            return null;
        }

        if (\strlen($body) > self::MAX_RESPONSE_BYTES) {
            return null;
        }

        $data = json_decode($body, true, 32);

        return \is_array($data) ? $data : null;
    }

    /**
     * @param array<string, mixed> $seal
     *
     * @return array{category: string, payload_b64: string, seal: array<string, mixed>}
     */
    private function done(
        string $action,
        string $category,
        string $requestId,
        int $status,
        float $startedAt,
        string $payloadB64 = '',
        array $seal = [],
    ): array {
        $this->logger?->info('File Inspector: edition exchange completed.', [
            'operation'  => $action,
            'result'     => $category,
            'status'     => $status,
            'request_id' => $requestId,
            'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        return ['category' => $category, 'payload_b64' => $payloadB64, 'seal' => $seal];
    }

    private function randomId(): string
    {
        return bin2hex(random_bytes(16));
    }
}

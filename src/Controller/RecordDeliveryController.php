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

namespace Vtinnovations\FileInspector\Controller;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Vtinnovations\FileInspector\Dto\EditionProfile;
use Vtinnovations\FileInspector\Service\DeliveryAuthenticator;
use Vtinnovations\FileInspector\Service\EditionRegistrar;

/**
 * The public endpoint the vendor delivers record updates to, instead of waiting to be asked.
 *
 * Deliberately thin. It enforces the shape of a request — method, media type, size — and hands
 * everything else to the components that authenticate and apply it. There is no session here and the
 * route is anonymous by necessity, which is exactly why the request must prove itself
 * cryptographically; a claimed origin would prove nothing.
 *
 * Every refusal returns the same bare response, because telling a caller *which* check it failed is
 * a map for getting past the next one.
 */
class RecordDeliveryController
{
    /** The whole packet is a record and some metadata; anything larger is not one. */
    private const MAX_BODY_BYTES = 64 * 1024;

    public function __construct(
        private readonly DeliveryAuthenticator $authenticator,
        private readonly EditionRegistrar $registrar,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    // Every method is routed, not just POST: the contract requires a GET to answer 405 rather than
    // 404, so an operator can confirm the endpoint exists without being able to drive it.
    #[Route(
        EditionProfile::DELIVERY_PATH,
        name: 'file_inspector_record_delivery',
        defaults: ['_scope' => 'frontend', '_token_check' => false],
    )]
    public function __invoke(Request $request): JsonResponse
    {
        if (!$request->isMethod('POST')) {
            return new JsonResponse(['status' => 'method_not_allowed'], 405, ['Allow' => 'POST']);
        }

        if (!str_starts_with((string) $request->headers->get('Content-Type', ''), 'application/json')) {
            return new JsonResponse(['status' => 'unsupported_media_type'], 415);
        }

        // Capped on the declared length first, so an oversized body is refused before it is read.
        if ((int) $request->headers->get('Content-Length', '0') > self::MAX_BODY_BYTES) {
            return new JsonResponse(['status' => 'payload_too_large'], 413);
        }

        $body = (string) $request->getContent();

        if (\strlen($body) > self::MAX_BODY_BYTES) {
            return new JsonResponse(['status' => 'payload_too_large'], 413);
        }

        $verdict = $this->authenticator->authenticate($request, $body);

        if (DeliveryAuthenticator::REJECT === $verdict['status']) {
            return $this->refused();
        }

        if (DeliveryAuthenticator::REPEAT === $verdict['status']) {
            $this->log('already_processed', $verdict['request_id'], $verdict['version']);

            return new JsonResponse([
                'status'          => 'already_processed',
                'request_id'      => $verdict['request_id'],
                'license_version' => $verdict['version'],
            ]);
        }

        $result = $this->registrar->applyDelivery(
            $verdict['data'],
            $verdict['request_id'],
            $verdict['nonce'],
            $verdict['body_hash'],
        );

        $this->log($result['status'], $verdict['request_id'], $result['version']);

        if ('unauthorized' === $result['status']) {
            return $this->refused();
        }

        return new JsonResponse([
            'status'          => $result['status'],
            'request_id'      => $verdict['request_id'],
            'license_version' => $result['version'],
        ], $result['code']);
    }

    /** One shape for every refusal, so nothing can be learned from which one came back. */
    private function refused(): JsonResponse
    {
        return new JsonResponse(['status' => 'unauthorized'], 401);
    }

    /**
     * Correlation id, outcome and applied version only. Never the packet, the payload, the nonce,
     * the signature or any digest of them.
     */
    private function log(string $result, string $requestId, int $version): void
    {
        $this->logger?->info('File Inspector: record delivery handled.', [
            'operation'  => 'delivery',
            'result'     => $result,
            'request_id' => $requestId,
            'version'    => $version,
        ]);
    }
}

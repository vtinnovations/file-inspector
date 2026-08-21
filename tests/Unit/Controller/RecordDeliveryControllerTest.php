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

namespace Vtinnovations\FileInspector\Tests\Unit\Controller;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Vtinnovations\FileInspector\Controller\RecordDeliveryController;
use Vtinnovations\FileInspector\Dto\EditionProfile;
use Vtinnovations\FileInspector\Tests\Support\BuildsEditionStack;
use Vtinnovations\FileInspector\Tests\Support\EditionStack;

/**
 * The public endpoint, exercised through the real authentication and application chain.
 */
final class RecordDeliveryControllerTest extends TestCase
{
    use BuildsEditionStack;

    private EditionStack $stack;
    private RecordDeliveryController $controller;

    protected function setUp(): void
    {
        $this->stack      = $this->buildStack();
        $this->controller = new RecordDeliveryController($this->stack->authenticator, $this->stack->registrar);
    }

    protected function tearDown(): void
    {
        $this->stack->cleanUp();
    }

    public function testGetAnswers405WithAnAllowHeaderRatherThan404(): void
    {
        $response = ($this->controller)(Request::create(EditionProfile::DELIVERY_PATH, 'GET'));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('POST', $response->headers->get('Allow'));
    }

    public function testAnUnsupportedMediaTypeIs415(): void
    {
        $request = Request::create(EditionProfile::DELIVERY_PATH, 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'], '{}');

        self::assertSame(415, ($this->controller)($request)->getStatusCode());
    }

    public function testAnOversizedBodyIs413(): void
    {
        $request = Request::create(
            EditionProfile::DELIVERY_PATH,
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            str_repeat('x', 65 * 1024),
        );

        self::assertSame(413, ($this->controller)($request)->getStatusCode());
    }

    public function testAnUnsignedRequestIsRefusedGenerically(): void
    {
        $request = Request::create(
            EditionProfile::DELIVERY_PATH,
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{"action":"license_update"}',
        );

        $response = ($this->controller)($request);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('{"status":"unauthorized"}', $response->getContent());
    }

    public function testAValidDeliveryIsAppliedAtomically(): void
    {
        [$request, $body] = $this->delivery(9);

        $response = ($this->controller)($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['status' => 'updated', 'request_id' => 'req-1', 'license_version' => 9],
            json_decode((string) $response->getContent(), true),
        );
        self::assertSame(9, $this->stack->resolver->authenticatedVersion());
        self::assertNotNull($this->stack->store->readSeal(), 'The seal is stored with the record.');
    }

    public function testAnExactRetryIsAnsweredWithoutReapplying(): void
    {
        [$request, $body] = $this->delivery(9);
        ($this->controller)($request);

        // Same id, same body, same signature: the vendor is retrying, not delivering something new.
        [$retry] = $this->delivery(9, reuse: [$request, $body]);
        $response = ($this->controller)($retry);

        self::assertSame(
            ['status' => 'already_processed', 'request_id' => 'req-1', 'license_version' => 9],
            json_decode((string) $response->getContent(), true),
        );
    }

    public function testAnOlderVersionCannotRollTheInstallationBack(): void
    {
        [$request] = $this->delivery(9);
        ($this->controller)($request);

        [$older] = $this->delivery(8, requestId: 'req-2', nonce: 'nonce-2');
        $response = ($this->controller)($older);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(9, $this->stack->resolver->authenticatedVersion());
    }

    public function testADeliveryAddressedToAnotherInstallationIsRefused(): void
    {
        [$request] = $this->delivery(9, domain: 'someone-else.example.net');

        self::assertSame(401, ($this->controller)($request)->getStatusCode());
        self::assertSame(0, $this->stack->resolver->authenticatedVersion(), 'Nothing was written.');
    }

    /**
     * @param array{0: Request, 1: string}|null $reuse
     *
     * @return array{0: Request, 1: string}
     */
    private function delivery(
        int $version,
        string $requestId = 'req-1',
        string $nonce = 'nonce-1',
        string $domain = 'example.com',
        ?array $reuse = null,
    ): array {
        if (null !== $reuse) {
            return $reuse;
        }

        $timestamp = (string) time();
        $record    = $this->stack->factory->record([
            'license_version' => $version,
            'license_domain'  => $domain,
            'license_domains' => [$domain],
        ]);

        $body = (string) json_encode([
            'action'              => 'license_update',
            'project'             => EditionProfile::PROJECT,
            'project_slug'        => EditionProfile::SLUG,
            'product_id'          => EditionProfile::PRODUCT_ID,
            'domain'              => $domain,
            'request_id'          => $requestId,
            'timestamp'           => $timestamp,
            'nonce'               => $nonce,
            'license_payload_b64' => base64_encode($record),
            'integrity'           => $this->stack->factory->seal($record, ['license_version' => $version]),
        ]);

        $signature = base64_encode(sodium_crypto_sign_detached(
            implode("\n", ['POST', EditionProfile::DELIVERY_PATH, $requestId, $timestamp, $nonce, hash('sha256', $body)]),
            $this->stack->factory->secretKey,
        ));

        $request = Request::create(EditionProfile::DELIVERY_PATH, 'POST', [], [], [], [
            'CONTENT_TYPE'         => 'application/json',
            'HTTP_X_VT_REQUEST_ID' => $requestId,
            'HTTP_X_VT_TIMESTAMP'  => $timestamp,
            'HTTP_X_VT_NONCE'      => $nonce,
            'HTTP_X_VT_KEY_ID'     => 'test-2026a',
            'HTTP_X_VT_SIGNATURE'  => $signature,
        ], $body);

        return [$request, $body];
    }
}

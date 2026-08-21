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

namespace Vtinnovations\FileInspector\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Vtinnovations\FileInspector\Dto\EditionProfile;
use Vtinnovations\FileInspector\Repository\ExchangeJournal;
use Vtinnovations\FileInspector\Service\DeliveryAuthenticator;
use Vtinnovations\FileInspector\Service\ReleaseAnchors;
use Vtinnovations\FileInspector\Tests\Support\RecordFactory;

/**
 * vt-one/request-sig-v1, plus everything a signature alone cannot decide: freshness, single use and
 * the difference between an honest retry and a reused identity.
 */
final class DeliveryAuthenticatorTest extends TestCase
{
    private RecordFactory $factory;
    private string $projectDir;
    private ExchangeJournal $journal;

    protected function setUp(): void
    {
        $this->factory    = new RecordFactory();
        $this->projectDir = sys_get_temp_dir() . '/fi-auth-' . bin2hex(random_bytes(6));
        $this->journal    = new ExchangeJournal($this->projectDir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->projectDir . '/var/file_inspector/state/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->projectDir . '/var/file_inspector/state');
        @rmdir($this->projectDir . '/var/file_inspector');
        @rmdir($this->projectDir . '/var');
        @rmdir($this->projectDir);
    }

    public function testTheSignedMessageIsTheSixLineContract(): void
    {
        $authenticator = $this->authenticator();

        self::assertSame(
            "POST\n/rest/api/v1/file-inspector-license-updater\nreq-1\n1784882547\nnonce-1\n" . hash('sha256', 'BODY'),
            $authenticator->signedMessage('post', EditionProfile::DELIVERY_PATH, 'req-1', '1784882547', 'nonce-1', 'BODY'),
        );
    }

    public function testAProperlySignedDeliveryIsAccepted(): void
    {
        $verdict = $this->authenticator()->authenticate(...$this->request());

        self::assertSame(DeliveryAuthenticator::OK, $verdict['status']);
        self::assertSame('req-1', $verdict['request_id']);
        self::assertSame('license_update', $verdict['data']['action']);
    }

    public function testAnUnsignedOrForgedRequestIsRefused(): void
    {
        [$request, $body] = $this->request(headers: ['X-VT-Signature' => base64_encode(random_bytes(64))]);

        self::assertSame(DeliveryAuthenticator::REJECT, $this->authenticator()->authenticate($request, $body)['status']);
    }

    public function testAKeyThisBuildDoesNotHoldIsRefused(): void
    {
        [$request, $body] = $this->request(headers: ['X-VT-Key-ID' => 'someone-elses-key']);

        self::assertSame(DeliveryAuthenticator::REJECT, $this->authenticator()->authenticate($request, $body)['status']);
    }

    public function testARequestPurposeIsRequired(): void
    {
        $authenticator = new DeliveryAuthenticator($this->factory->anchors(['record', 'envelope']), $this->journal);
        [$request, $body] = $this->request();

        self::assertSame(DeliveryAuthenticator::REJECT, $authenticator->authenticate($request, $body)['status']);
    }

    public function testStaleAndFutureTimestampsAreRefused(): void
    {
        foreach ([time() - 3600, time() + 3600] as $timestamp) {
            [$request, $body] = $this->request(['timestamp' => (string) $timestamp]);

            self::assertSame(DeliveryAuthenticator::REJECT, $this->authenticator()->authenticate($request, $body)['status']);
        }
    }

    public function testHeaderAndBodyMetadataMustAgree(): void
    {
        // The signature covers the headers, not the body's copy of them, so the two are compared.
        foreach (['request_id' => 'other-id', 'nonce' => 'other-nonce', 'timestamp' => '1'] as $field => $value) {
            [$request, $body] = $this->request(bodyOverrides: [$field => $value]);

            self::assertSame(
                DeliveryAuthenticator::REJECT,
                $this->authenticator()->authenticate($request, $body)['status'],
                $field,
            );
        }
    }

    public function testADeliveryForAnotherProductIsRefused(): void
    {
        [$request, $body] = $this->request(bodyOverrides: ['project_slug' => 'brickie']);

        self::assertSame(DeliveryAuthenticator::REJECT, $this->authenticator()->authenticate($request, $body)['status']);
    }

    public function testAnExactRetryIsIdempotentRatherThanReapplied(): void
    {
        [$request, $body] = $this->request();

        $this->journal->remember('req-1', 'nonce-1', hash('sha256', $body), 9);

        $verdict = $this->authenticator()->authenticate($request, $body);

        self::assertSame(DeliveryAuthenticator::REPEAT, $verdict['status']);
        self::assertSame(9, $verdict['version']);
    }

    public function testTheSameIdWithDifferentContentIsRefused(): void
    {
        [$request, $body] = $this->request();

        $this->journal->remember('req-1', 'nonce-1', hash('sha256', 'a completely different body'), 9);

        self::assertSame(DeliveryAuthenticator::REJECT, $this->authenticator()->authenticate($request, $body)['status']);
    }

    public function testASpentNonceCannotBeReusedUnderANewId(): void
    {
        [$request, $body] = $this->request(['requestId' => 'req-2']);

        $this->journal->remember('req-1', 'nonce-1', hash('sha256', 'earlier body'), 9);

        self::assertSame(DeliveryAuthenticator::REJECT, $this->authenticator()->authenticate($request, $body)['status']);
    }

    private function authenticator(): DeliveryAuthenticator
    {
        return new DeliveryAuthenticator($this->factory->anchors(), $this->journal);
    }

    /**
     * @param array{requestId?: string, timestamp?: string, nonce?: string} $meta
     * @param array<string, mixed>                                          $bodyOverrides
     * @param array<string, string>                                         $headers
     *
     * @return array{0: Request, 1: string}
     */
    private function request(array $meta = [], array $bodyOverrides = [], array $headers = []): array
    {
        $requestId = $meta['requestId'] ?? 'req-1';
        $timestamp = $meta['timestamp'] ?? (string) time();
        $nonce     = $meta['nonce'] ?? 'nonce-1';

        $record = $this->factory->record(['license_version' => 9]);
        $body   = (string) json_encode(array_merge([
            'action'              => 'license_update',
            'project'             => EditionProfile::PROJECT,
            'project_slug'        => EditionProfile::SLUG,
            'product_id'          => EditionProfile::PRODUCT_ID,
            'domain'              => 'example.com',
            'request_id'          => $requestId,
            'timestamp'           => $timestamp,
            'nonce'               => $nonce,
            'license_payload_b64' => base64_encode($record),
            'integrity'           => $this->factory->seal($record, ['license_version' => 9]),
        ], $bodyOverrides));

        $signature = base64_encode(sodium_crypto_sign_detached(
            implode("\n", ['POST', EditionProfile::DELIVERY_PATH, $requestId, $timestamp, $nonce, hash('sha256', $body)]),
            $this->factory->secretKey,
        ));

        $server = [
            'CONTENT_TYPE'         => 'application/json',
            'HTTP_X_VT_REQUEST_ID' => $requestId,
            'HTTP_X_VT_TIMESTAMP'  => $timestamp,
            'HTTP_X_VT_NONCE'      => $nonce,
            'HTTP_X_VT_KEY_ID'     => 'test-2026a',
            'HTTP_X_VT_SIGNATURE'  => $signature,
        ];

        foreach ($headers as $name => $value) {
            $server['HTTP_' . str_replace('-', '_', strtoupper($name))] = $value;
        }

        return [Request::create(EditionProfile::DELIVERY_PATH, 'POST', [], [], [], $server, $body), $body];
    }
}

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
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Vtinnovations\FileInspector\Service\VendorExchange;
use Vtinnovations\FileInspector\Tests\Support\CapturingLogger;
use Vtinnovations\FileInspector\Tests\Support\RecordFactory;

/**
 * The outbound half: a fixed destination, an exact payload, and a log that gives nothing away.
 */
final class VendorExchangeTest extends TestCase
{
    private const KEY = 'FI-SECRET-KEY-9911';

    /** Names that must never appear as a log context key. */
    private const FORBIDDEN_CONTEXT_KEYS = [
        'request_packet', 'response_packet', 'request_body', 'response_body', 'nonce',
        'license_payload_b64', 'license_md5', 'signature', 'request_sha256', 'response_sha256',
        'licence_key_sha256', 'license_key_sha256', 'licence_key_length', 'license_key_length',
        'license_key', 'exception',
    ];

    public function testTheDestinationIsFixedAndRedirectsAreDisabled(): void
    {
        $seen = [];

        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = ['method' => $method, 'url' => $url, 'options' => $options];

            return $this->answer($options);
        });

        (new VendorExchange($client))->exchange(self::KEY, 'example.com', VendorExchange::ACTION_ACTIVATE);

        self::assertSame('POST', $seen['method']);
        self::assertSame('https://www.v-t.one/api/v1/verify', $seen['url']);
        self::assertSame(0, $seen['options']['max_redirects']);
        self::assertLessThanOrEqual(12, $seen['options']['max_duration']);
    }

    public function testOnlyTheDocumentedFieldsAreSent(): void
    {
        $sent = [];

        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = json_decode((string) $options['body'], true);

            return $this->answer($options);
        });

        (new VendorExchange($client))->exchange(self::KEY, 'example.com', VendorExchange::ACTION_REFRESH, 7);

        self::assertSame([
            'action', 'project', 'project_slug', 'product_id', 'license_key', 'domain',
            'request_id', 'timestamp', 'nonce', 'current_license_version',
        ], array_keys($sent));
    }

    public function testAnOversizedAnswerIsRefusedBeforeItIsTrusted(): void
    {
        $client = new MockHttpClient([new MockResponse(
            (string) json_encode(['status' => 'valid', 'padding' => str_repeat('x', 200 * 1024)]),
            ['response_headers' => ['content-type' => 'application/json']],
        )]);

        self::assertSame(
            VendorExchange::UNREADABLE,
            (new VendorExchange($client))->exchange(self::KEY, 'example.com', VendorExchange::ACTION_ACTIVATE)['category'],
        );
    }

    public function testTheLogCarriesOperationalMetadataOnly(): void
    {
        $logger  = new CapturingLogger();
        $factory = new RecordFactory();
        $record  = $factory->record();

        $client = new MockHttpClient(fn (string $method, string $url, array $options): MockResponse => new MockResponse(
            (string) json_encode([
                'status'              => 'valid',
                'request_id'          => json_decode((string) $options['body'], true)['request_id'],
                'license_payload_b64' => base64_encode($record),
                'integrity'           => $factory->seal($record),
            ]),
            ['response_headers' => ['content-type' => 'application/json']],
        ));

        (new VendorExchange($client, $logger))->exchange(self::KEY, 'example.com', VendorExchange::ACTION_ACTIVATE);

        $dump = $logger->dump();

        self::assertNotSame('', $dump, 'The exchange should leave an operational trace.');
        self::assertStringNotContainsString(self::KEY, $dump);
        self::assertStringNotContainsString(base64_encode($record), $dump);
        self::assertStringNotContainsString(md5($record), $dump);
        self::assertStringNotContainsString(hash('sha256', self::KEY), $dump);
        self::assertStringNotContainsString('license_domains', $dump);

        foreach (self::FORBIDDEN_CONTEXT_KEYS as $key) {
            self::assertNotContains($key, $logger->contextKeys());
        }
    }

    public function testAFailedExchangeLogsNothingAboutTheCause(): void
    {
        $logger = new CapturingLogger();
        $client = new MockHttpClient([new MockResponse('Internal error at /var/www/secret/path', ['http_code' => 500])]);

        (new VendorExchange($client, $logger))->exchange(self::KEY, 'example.com', VendorExchange::ACTION_ACTIVATE);

        self::assertStringNotContainsString('/var/www', $logger->dump());
        self::assertStringNotContainsString('Internal error', $logger->dump());
        self::assertStringContainsString('unavailable', $logger->dump());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function answer(array $options): MockResponse
    {
        return new MockResponse(
            (string) json_encode([
                'status'     => 'invalid',
                'request_id' => json_decode((string) $options['body'], true)['request_id'],
            ]),
            ['response_headers' => ['content-type' => 'application/json']],
        );
    }
}

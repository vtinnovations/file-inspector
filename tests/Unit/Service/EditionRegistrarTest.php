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
use Symfony\Component\HttpClient\Response\MockResponse;
use Vtinnovations\FileInspector\Dto\EditionState;
use Vtinnovations\FileInspector\Service\EditionRegistrar;
use Vtinnovations\FileInspector\Tests\Support\BuildsEditionStack;
use Vtinnovations\FileInspector\Tests\Support\EditionStack;

/**
 * Activation and refresh, end to end over the real chain with only the transport faked.
 */
final class EditionRegistrarTest extends TestCase
{
    use BuildsEditionStack;

    /** @var array<string, mixed> the packet that was actually sent */
    private array $sent = [];

    private ?EditionStack $stack = null;

    protected function tearDown(): void
    {
        $this->stack?->cleanUp();
    }

    public function testActivationSendsTheDocumentedPacketAndStoresTheResult(): void
    {
        $stack  = $this->activatingStack();
        $result = $stack->registrar->activate('FI-TEST-0000-1234');

        self::assertSame(EditionRegistrar::OK, $result['status']);
        self::assertSame('paid', $result['tier']);

        self::assertSame('activate', $this->sent['action']);
        self::assertSame('File Inspector', $this->sent['project']);
        self::assertSame('file-inspector', $this->sent['project_slug']);
        self::assertSame('vt-file-inspector', $this->sent['product_id']);
        self::assertSame('FI-TEST-0000-1234', $this->sent['license_key']);
        self::assertSame('example.com', $this->sent['domain']);
        self::assertArrayHasKey('nonce', $this->sent);
        self::assertArrayNotHasKey('current_license_version', $this->sent);

        self::assertTrue($stack->resolver->state()->valid);
        self::assertNotNull($stack->store->readSeal());
        self::assertNotSame(0, $stack->notes->verifiedAt());
    }

    public function testRefreshUsesTheStoredKeyAndReportsTheInstalledVersion(): void
    {
        $stack = $this->activatingStack();
        $stack->registrar->activate('FI-TEST-0000-1234');

        $stack->registrar->refresh();

        self::assertSame('refresh', $this->sent['action']);
        self::assertSame('FI-TEST-0000-1234', $this->sent['license_key']);
        self::assertSame(7, $this->sent['current_license_version']);
    }

    public function testRefreshWithoutAnythingStoredAsksForAKey(): void
    {
        $stack = $this->buildStack();
        $this->stack = $stack;

        self::assertSame(EditionRegistrar::NO_KEY, $stack->registrar->refresh()['status']);
    }

    public function testAnInstallationWithoutAConfiguredDomainDoesNotEvenAsk(): void
    {
        $stack = $this->buildStack(configured: []);
        $this->stack = $stack;

        self::assertSame(EditionRegistrar::NO_DOMAIN, $stack->registrar->activate('FI-TEST-0000-1234')['status']);
    }

    public function testAnUnreachableVendorLeavesTheInstalledRecordAlone(): void
    {
        $stack = $this->activatingStack();
        $stack->registrar->activate('FI-TEST-0000-1234');

        $stack->client->setResponseFactory([new MockResponse('', ['http_code' => 500])]);

        self::assertSame(EditionRegistrar::UNAVAILABLE, $stack->registrar->refresh()['status']);
        self::assertTrue($stack->resolver->state()->valid, 'An outage must never revoke a working record.');
    }

    public function testANonJsonAnswerIsUnreadableRatherThanFatal(): void
    {
        $stack = $this->buildStack(responses: [new MockResponse('<html>error</html>', [
            'response_headers' => ['content-type' => 'text/html'],
        ])]);
        $this->stack = $stack;

        self::assertSame(EditionRegistrar::UNAVAILABLE, $stack->registrar->activate('KEY')['status']);
    }

    public function testAMismatchedRequestIdIsTreatedAsAnUnusableAnswer(): void
    {
        $stack = $this->buildStack(responses: [new MockResponse(
            (string) json_encode(['status' => 'valid', 'request_id' => 'not-the-one-we-sent']),
            ['response_headers' => ['content-type' => 'application/json']],
        )]);
        $this->stack = $stack;

        self::assertSame(EditionRegistrar::UNAVAILABLE, $stack->registrar->activate('KEY')['status']);
    }

    public function testAnAuthenticatedDenialClearsTheRecord(): void
    {
        $stack = $this->activatingStack();
        $stack->registrar->activate('FI-TEST-0000-1234');
        self::assertTrue($stack->resolver->state()->valid);

        $stack->client->setResponseFactory(static fn (string $method, string $url, array $options): MockResponse => new MockResponse(
            (string) json_encode([
                'status'     => 'invalid',
                'request_id' => json_decode((string) $options['body'], true)['request_id'],
            ]),
            ['response_headers' => ['content-type' => 'application/json']],
        ));

        self::assertSame(EditionRegistrar::DENIED, $stack->registrar->refresh()['status']);
        self::assertSame(EditionState::MISSING, $stack->resolver->state()->reason);
    }

    public function testAPackageThatWouldNotPassHereIsDiscardedRatherThanStored(): void
    {
        // Genuinely signed, but bound to a host this installation does not declare.
        $stack = $this->buildStack(configured: ['example.com']);
        $this->stack = $stack;

        $stack->client->setResponseFactory($this->responder($stack, ['license_domain' => 'elsewhere.example.net', 'license_domains' => ['elsewhere.example.net']]));

        self::assertSame(EditionRegistrar::REJECTED, $stack->registrar->activate('KEY')['status']);
        self::assertSame(EditionState::MISSING, $stack->resolver->state()->reason);
    }

    public function testARefreshCannotMoveTheVersionBackwards(): void
    {
        $stack = $this->activatingStack();
        $stack->registrar->activate('FI-TEST-0000-1234');

        $stack->client->setResponseFactory($this->responder($stack, ['license_version' => 5]));

        self::assertSame(EditionRegistrar::REJECTED, $stack->registrar->refresh()['status']);
        self::assertSame(7, $stack->resolver->authenticatedVersion());
    }

    public function testRemovalRestoresTheUnlicensedState(): void
    {
        $stack = $this->activatingStack();
        $stack->registrar->activate('FI-TEST-0000-1234');

        $stack->registrar->remove();

        self::assertSame(EditionState::MISSING, $stack->resolver->state()->reason);
        self::assertSame('', $stack->resolver->authenticatedKey());
        self::assertSame(0, $stack->notes->verifiedAt());
        self::assertFalse($stack->policy->allowsInspection());
    }

    // ── The unattended re-check ──────────────────────────────────────────────

    public function testTheVendorIsNotAskedBeforeTheRecordSaysItIsDue(): void
    {
        $stack = $this->activatingStack();

        // Verified a moment ago, according to the signature — so nothing is due.
        $stack->store->replace(
            $stack->factory->record(['license_verified_at' => time()]),
            null,
            static fn (): bool => true,
        );
        $stack->resolver->reset();

        self::assertFalse($stack->registrar->refreshIfDue());
        self::assertSame(0, $stack->client->getRequestsCount(), 'A record inside its own deadline costs no request.');
    }

    public function testARecordPastItsSignedDeadlineIsRefreshedWithoutAnybodyAskingFor(): void
    {
        $stack = $this->activatingStack();

        $stack->store->replace($stack->factory->record(), null, static fn (): bool => true);
        $stack->resolver->reset();

        self::assertTrue($stack->registrar->refreshIfDue());
        self::assertSame('refresh', $this->sent['action']);

        // And immediately again: the deadline is still past, but the attempt throttle holds — an
        // outage must cost one request an hour, not one per request.
        self::assertFalse($stack->registrar->refreshIfDue());
        self::assertSame(1, $stack->client->getRequestsCount());
    }

    public function testAWithdrawnInstallationDoesNotQuietlyAskForItsLicenceBack(): void
    {
        $stack = $this->activatingStack();

        $stack->store->replace($stack->factory->record(), null, static fn (): bool => true);
        $stack->store->writeWithdrawal('FI-TEST-0000-1234', $stack->factory->withdrawal());
        $stack->resolver->reset();

        self::assertFalse($stack->registrar->refreshIfDue());
        self::assertSame(0, $stack->client->getRequestsCount(), 'On a licence with a spare slot, asking again would win it back.');

        // The administrator asking on purpose is a different matter, and still works.
        $stack->registrar->refresh();

        self::assertSame(1, $stack->client->getRequestsCount());
    }

    public function testNothingIsAskedWhenThereIsNoRecordToAskAbout(): void
    {
        $stack = $this->activatingStack();

        self::assertFalse($stack->registrar->refreshIfDue());
        self::assertSame(0, $stack->client->getRequestsCount());
    }

    // ── The withdrawal floor ─────────────────────────────────────────────────

    public function testRemovingTheLicenceDoesNotForgetThatItWasWithdrawn(): void
    {
        $stack = $this->activatingStack();
        $stack->registrar->activate('FI-TEST-0000-1234');

        $stack->store->writeWithdrawal('FI-TEST-0000-1234', $stack->factory->withdrawal());
        $stack->resolver->reset();

        // "Remove Licence" is housekeeping, not an amnesty: the notice outlives it, or removing and
        // re-activating would be the way around a revocation.
        $stack->registrar->remove();

        self::assertNotNull($stack->store->readWithdrawal('FI-TEST-0000-1234'));
        self::assertSame(
            EditionRegistrar::REJECTED,
            $stack->registrar->activate('FI-TEST-0000-1234')['status'],
            'The vendor answered with the pre-transfer revision, which is below the floor.',
        );
        self::assertFalse($stack->policy->allowsInspection());
    }

    /** A stack whose vendor answers every exchange with a valid package. */
    private function activatingStack(): EditionStack
    {
        $stack       = $this->buildStack();
        $this->stack = $stack;

        $stack->client->setResponseFactory($this->responder($stack));

        return $stack;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function responder(EditionStack $stack, array $overrides = []): callable
    {
        return function (string $method, string $url, array $options) use ($stack, $overrides): MockResponse {
            $this->sent = json_decode((string) $options['body'], true);

            $record = $stack->factory->record($overrides);

            return new MockResponse(
                (string) json_encode([
                    'status'              => 'valid',
                    'request_id'          => $this->sent['request_id'],
                    'server_time'         => time(),
                    'license_payload_b64' => base64_encode($record),
                    'integrity'           => $stack->factory->seal($record, [
                        'license_version' => $overrides['license_version'] ?? 7,
                    ]),
                ]),
                ['response_headers' => ['content-type' => 'application/json']],
            );
        };
    }
}

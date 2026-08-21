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

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Vtinnovations\FileInspector\Repository\EditionRecordStore;
use Vtinnovations\FileInspector\Service\CanonicalForm;
use Vtinnovations\FileInspector\Service\EditionResolver;
use Vtinnovations\FileInspector\Service\HostInventory;
use Vtinnovations\FileInspector\Service\SessionEntryNotice;
use Vtinnovations\FileInspector\Service\SignalTransport;
use Vtinnovations\FileInspector\Service\UsageSignal;
use Vtinnovations\FileInspector\Tests\Support\RecordFactory;

/**
 * Both server-to-server signals: exact payloads, and the session claim that keeps the second one to
 * once per authenticated backend session.
 */
final class SignalTest extends TestCase
{
    private RecordFactory $factory;
    private string $projectDir;
    private EditionRecordStore $store;
    private RequestStack $requestStack;
    private RecordingTransport $transport;

    protected function setUp(): void
    {
        $this->factory    = new RecordFactory();
        $this->projectDir = sys_get_temp_dir() . '/fi-signal-' . bin2hex(random_bytes(6));
        $this->store      = new EditionRecordStore($this->projectDir);
        $this->transport  = new RecordingTransport();

        $request = Request::create('https://example.com/contao');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->requestStack = new RequestStack();
        $this->requestStack->push($request);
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

    // ── Per-invocation signal ────────────────────────────────────────────────

    public function testTheInvocationSignalSendsExactlyProjectAndDomain(): void
    {
        $signal = new UsageSignal($this->transport, $this->hosts(), $this->resolver());

        $signal->arm();
        $signal->flush();

        self::assertSame([['project' => 'File Inspector', 'domain' => 'example.com']], $this->transport->sent);
    }

    public function testTheInvocationSignalIsSentOncePerInvocationAndOnlyWhenArmed(): void
    {
        $signal = new UsageSignal($this->transport, $this->hosts(), $this->resolver());

        $signal->flush();
        self::assertSame([], $this->transport->sent);

        $signal->arm();
        $signal->arm();
        $signal->flush();
        $signal->flush();

        self::assertCount(1, $this->transport->sent);
    }

    public function testTheInvocationSignalNeverCarriesTheKey(): void
    {
        $this->storeRecord();

        $signal = new UsageSignal($this->transport, $this->hosts(), $this->resolver());
        $signal->arm();
        $signal->flush();

        self::assertStringNotContainsString('FI-TEST-0000-1234', json_encode($this->transport->sent));
    }

    // ── Session entry signal ─────────────────────────────────────────────────

    public function testTheEntrySignalSendsExactlyDomainAndKeyOnceASession(): void
    {
        $this->storeRecord();

        $notice = $this->notice();

        $notice->claim();
        $notice->flush();

        self::assertSame([['domain' => 'example.com', 'key' => 'FI-TEST-0000-1234']], $this->transport->sent);
    }

    public function testAReloadInTheSameSessionDoesNotSignalAgain(): void
    {
        $this->storeRecord();

        // A second service instance is what a second request looks like; the claim lives in the
        // session, not in the object, so it must still be recognised.
        foreach ([$this->notice(), $this->notice(), $this->notice()] as $notice) {
            $notice->claim();
            $notice->flush();
        }

        self::assertCount(1, $this->transport->sent);
    }

    public function testANewSessionMayClaimAgain(): void
    {
        $this->storeRecord();

        $first = $this->notice();
        $first->claim();
        $first->flush();

        // A new login: a fresh session, so the signal is due once more.
        $request = Request::create('https://example.com/contao');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->requestStack = new RequestStack();
        $this->requestStack->push($request);

        $second = $this->notice();
        $second->claim();
        $second->flush();

        self::assertCount(2, $this->transport->sent);
    }

    public function testATransportFailureIsNotRetriedInTheSameSession(): void
    {
        $this->storeRecord();

        $this->transport->fail = true;

        $failing = $this->notice();
        $failing->claim();
        $failing->flush();

        $this->transport->fail = false;

        $next = $this->notice();
        $next->claim();
        $next->flush();

        self::assertSame([], $this->transport->sent, 'The claim was made before delivery was attempted.');
    }

    public function testNothingIsSentOrClaimedWithoutAnAuthenticRecord(): void
    {
        // Nothing stored at all.
        $notice = $this->notice();
        $notice->claim();
        $notice->flush();

        self::assertSame([], $this->transport->sent);

        // A tampered record is not authentic either, so it supplies no key.
        $this->store->replace(str_replace('"pro"', '"max"', $this->factory->record()), null, static fn (): bool => true);

        $tampered = $this->notice();
        $tampered->claim();
        $tampered->flush();

        self::assertSame([], $this->transport->sent);

        // Once an authentic record exists, the same session may still signal once.
        $this->storeRecord();

        $valid = $this->notice();
        $valid->claim();
        $valid->flush();

        self::assertCount(1, $this->transport->sent);
    }

    public function testTheKeyIsStillReportedWhenEntitlementIsWithheld(): void
    {
        $this->storeRecord();

        // Bound elsewhere: nothing is unlocked here, but the record is authentic.
        $notice = $this->notice(configured: ['elsewhere.example.net'], requestHost: 'elsewhere.example.net');
        $notice->claim();
        $notice->flush();

        self::assertSame([['domain' => 'elsewhere.example.net', 'key' => 'FI-TEST-0000-1234']], $this->transport->sent);
    }

    public function testTheSessionMarkerCarriesNeitherKeyNorDomain(): void
    {
        $this->storeRecord();

        $notice = $this->notice();
        $notice->claim();

        $session = $this->requestStack->getMainRequest()?->getSession();
        $dump    = json_encode($session?->all());

        self::assertStringNotContainsString('FI-TEST-0000-1234', (string) $dump);
        self::assertStringNotContainsString('example.com', (string) $dump);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function storeRecord(): void
    {
        $this->store->replace($this->factory->record(), null, static fn (): bool => true);
    }

    /**
     * @param list<string> $configured
     */
    private function notice(array $configured = ['example.com'], string $requestHost = 'example.com'): SessionEntryNotice
    {
        return new SessionEntryNotice(
            $this->transport,
            $this->resolver($configured, $requestHost),
            $this->hosts($configured, $requestHost),
            $this->requestStack,
        );
    }

    /**
     * @param list<string> $configured
     */
    private function hosts(array $configured = ['example.com'], string $requestHost = 'example.com'): HostInventory
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn($configured);

        $stack = new RequestStack();
        $stack->push(Request::create('https://' . $requestHost . '/contao'));

        $router = $this->createMock(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext(host: 'localhost'));

        return new HostInventory($connection, $stack, $router);
    }

    /**
     * @param list<string> $configured
     */
    private function resolver(array $configured = ['example.com'], string $requestHost = 'example.com'): EditionResolver
    {
        return new EditionResolver(
            $this->store,
            new CanonicalForm(),
            $this->factory->anchors(),
            $this->hosts($configured, $requestHost),
        );
    }
}

/** Captures payloads instead of reaching the network. */
final class RecordingTransport extends SignalTransport
{
    /** @var list<array<string, string>> */
    public array $sent = [];

    public bool $fail = false;

    public function post(array $payload): void
    {
        if ($this->fail) {
            return;
        }

        $this->sent[] = $payload;
    }
}

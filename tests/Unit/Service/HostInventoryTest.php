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
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Vtinnovations\FileInspector\Service\HostInventory;

/**
 * Host handling is exact-match only. Normalisation may change how a host is written; it must never
 * change which host it is, and nothing here may widen a record's scope.
 */
final class HostInventoryTest extends TestCase
{
    public function testNormalisationOnlyChangesRepresentation(): void
    {
        $hosts = $this->inventory();

        self::assertSame('example.com', $hosts->normalize('EXAMPLE.COM'));
        self::assertSame('example.com', $hosts->normalize('example.com.'));
        self::assertSame('example.com', $hosts->normalize('example.com:8443'));
        self::assertSame('example.com', $hosts->normalize(' https://example.com/path '));
        self::assertSame('xn--bcher-kva.example.com', $hosts->normalize('bücher.example.com'));
    }

    public function testWwwIsNeverStrippedAndSubdomainsStayDistinct(): void
    {
        $hosts = $this->inventory();

        self::assertSame('www.example.com', $hosts->normalize('www.example.com'));
        self::assertNotSame($hosts->normalize('example.com'), $hosts->normalize('www.example.com'));
        self::assertNotSame($hosts->normalize('example.com'), $hosts->normalize('shop.example.com'));
        self::assertNotSame($hosts->normalize('shop.example.com'), $hosts->normalize('admin.shop.example.com'));
    }

    public function testAddressesAndUnusableHostsAreRefused(): void
    {
        $hosts = $this->inventory();

        self::assertNull($hosts->normalize('203.0.113.7'));
        self::assertNull($hosts->normalize('[2001:db8::1]'));
        self::assertNull($hosts->normalize('localhost'));
        self::assertNull($hosts->normalize(''));
        self::assertNull($hosts->normalize('*.example.com'));
    }

    public function testTheInventoryIsBuiltFromConfigurationNotTheRequestHost(): void
    {
        $hosts = $this->inventory(
            ['staging.example.com', 'example.com'],
            'attacker.example.net',
            'localhost',
        );

        self::assertSame(['example.com', 'staging.example.com'], $hosts->configured());
    }

    public function testTheRouterContextHostCountsAsConfiguration(): void
    {
        $hosts = $this->inventory([], 'example.com', 'example.com');

        self::assertSame(['example.com'], $hosts->configured());
    }

    public function testAnInstallationWithoutAnyConfiguredDomainHasNoInventory(): void
    {
        $hosts = $this->inventory([], 'anything.example.com', 'localhost');

        self::assertSame([], $hosts->configured());
        self::assertNull($hosts->verificationDomain());
    }

    public function testTheServedHostIsUsedForVerificationOnlyWhenItIsConfigured(): void
    {
        $configured = ['example.com', 'staging.example.com'];

        self::assertSame(
            'staging.example.com',
            $this->inventory($configured, 'staging.example.com', 'localhost')->verificationDomain(),
        );

        // Served under something that is not declared here: the declared primary is used instead.
        self::assertSame(
            'example.com',
            $this->inventory($configured, 'not-declared.example.net', 'localhost')->verificationDomain(),
        );
    }

    public function testPreferredPicksDeterministicallyWithinTheAuthorisedSet(): void
    {
        $hosts = $this->inventory(['example.com', 'staging.example.com'], 'staging.example.com', 'localhost');

        self::assertSame('staging.example.com', $hosts->preferred(['example.com', 'staging.example.com']));
        // The served host is not in the authorised set, so the choice falls back to the primary.
        self::assertSame('example.com', $hosts->preferred(['example.com']));
        self::assertSame('', $hosts->preferred([]));
    }

    /**
     * @param list<string> $rootDomains
     */
    private function inventory(array $rootDomains = [], string $requestHost = 'example.com', string $contextHost = 'localhost'): HostInventory
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn($rootDomains);

        $stack = new RequestStack();
        $stack->push(Request::create('https://' . $requestHost . '/contao'));

        $router = $this->createMock(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext(host: $contextHost));

        return new HostInventory($connection, $stack, $router);
    }
}

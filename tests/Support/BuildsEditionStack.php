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

namespace Vtinnovations\FileInspector\Tests\Support;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Vtinnovations\FileInspector\Repository\EditionNotes;
use Vtinnovations\FileInspector\Repository\EditionRecordStore;
use Vtinnovations\FileInspector\Repository\ExchangeJournal;
use Vtinnovations\FileInspector\Service\CanonicalForm;
use Vtinnovations\FileInspector\Service\DeliveryAuthenticator;
use Vtinnovations\FileInspector\Service\EditionRegistrar;
use Vtinnovations\FileInspector\Service\EditionResolver;
use Vtinnovations\FileInspector\Service\EntitlementPolicy;
use Vtinnovations\FileInspector\Service\HostInventory;
use Vtinnovations\FileInspector\Service\ReleaseAnchors;
use Vtinnovations\FileInspector\Service\SealedPackageReader;
use Vtinnovations\FileInspector\Service\VendorExchange;

/**
 * Assembles {@see EditionStack} from a TestCase, which is where the two doubles come from.
 */
trait BuildsEditionStack
{
    /**
     * @param list<string>                             $configured
     * @param callable|iterable<\Symfony\Contracts\HttpClient\ResponseInterface>|null $responses
     */
    private function buildStack(
        array $configured = ['example.com'],
        string $requestHost = 'example.com',
        callable|iterable|null $responses = null,
        ?ReleaseAnchors $anchors = null,
    ): EditionStack {
        $factory    = new RecordFactory();
        $projectDir = sys_get_temp_dir() . '/fi-stack-' . bin2hex(random_bytes(6));
        $anchors  ??= $factory->anchors();

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn($configured);

        $stack = new RequestStack();
        $stack->push(Request::create('https://' . $requestHost . '/contao'));

        $router = $this->createMock(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext(host: 'localhost'));

        $client = null === $responses ? new MockHttpClient() : new MockHttpClient($responses);

        $canonicalForm = new CanonicalForm();
        $hosts         = new HostInventory($connection, $stack, $router);
        $store         = new EditionRecordStore($projectDir);
        $journal       = new ExchangeJournal($projectDir);
        $notes         = new EditionNotes($projectDir);
        $resolver      = new EditionResolver($store, $canonicalForm, $anchors, $hosts);
        $reader        = new SealedPackageReader($canonicalForm, $anchors);
        $exchange      = new VendorExchange($client);

        return new EditionStack(
            $factory,
            $projectDir,
            $client,
            $store,
            $journal,
            $notes,
            $hosts,
            $resolver,
            new EditionRegistrar($exchange, $reader, $resolver, $store, $notes, $journal, $hosts, $anchors),
            new DeliveryAuthenticator($anchors, $journal),
            new EntitlementPolicy($resolver),
        );
    }
}

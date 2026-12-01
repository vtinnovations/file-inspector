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

namespace Vtinnovations\FileInspector\Tests\Unit\EventListener;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Vtinnovations\FileInspector\Dto\EditionState;
use Vtinnovations\FileInspector\EventListener\SettingsPanelListener;
use Vtinnovations\FileInspector\Repository\EditionRecordStore;
use Vtinnovations\FileInspector\Service\CanonicalForm;
use Vtinnovations\FileInspector\Service\EditionResolver;
use Vtinnovations\FileInspector\Service\HostInventory;
use Vtinnovations\FileInspector\Tests\Support\RecordFactory;

/**
 * The package shown in the licence section: exactly Free, Pro or Demo, and nothing inferred.
 *
 * The whole path is exercised — signed payload, resolver, state, label — because the point of the
 * fix is that the signed marker survives the trip to the render site. The section itself is drawn
 * from Contao's settings palette, so only the label resolver is invoked here.
 */
final class SettingsPanelPackageLabelTest extends TestCase
{
    private RecordFactory $factory;
    private string $projectDir;

    protected function setUp(): void
    {
        $this->factory    = new RecordFactory();
        $this->projectDir = sys_get_temp_dir() . '/fi-pkg-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->projectDir)) {
            @rmdir($this->projectDir);
        }
    }

    public function testTheSignedMarkerMakesAPaidPackageReadAsDemo(): void
    {
        self::assertSame('Demo', $this->labelFor(['license_is_demo' => true]));
    }

    public function testAPaidPackageWithoutTheMarkerReadsAsPro(): void
    {
        self::assertSame('Pro', $this->labelFor([]));
    }

    public function testTheFreePackageReadsAsFree(): void
    {
        self::assertSame('Free', $this->labelFor(['license_package' => 'free']));
    }

    public function testTheOlderDemoPackageStringStillReadsAsDemo(): void
    {
        self::assertSame('Demo', $this->labelFor(['license_package' => 'demo']));
    }

    public function testAFreeFallbackIsFreeAndNeverDemo(): void
    {
        // A lapsed paid licence re-issued on the free package: the vendor drops the marker with it.
        self::assertSame('Free', $this->labelFor([
            'license_package' => 'free',
            'free_available'  => true,
        ]));
    }

    public function testALapsedProRunningOnFreeFeaturesReadsAsFree(): void
    {
        // The local fallback, where the record itself is unchanged: paid capabilities are locked, so
        // the row says Free. Never Demo — expiry is not a demo marker.
        $state = $this->stateFor(['license_expires_at' => time() - 60, 'free_available' => true]);

        self::assertTrue($state->expiredFallback);
        self::assertTrue($state->isFree());
        self::assertSame('Free', $this->render($state));
    }

    public function testALapsedDemoIsStillReportedAsADemo(): void
    {
        // The marker outranks the fallback: what lapsed is still a demo, and that is the fact an
        // administrator looking at this row needs.
        self::assertSame('Demo', $this->labelFor([
            'license_is_demo'    => true,
            'license_expires_at' => time() - 60,
            'free_available'     => true,
        ]));
    }

    public function testALifetimeRecordStillReadsAsProRatherThanLifetime(): void
    {
        self::assertSame('Pro', $this->labelFor([
            'license_expires_at' => null,
            'license_lifetime'   => true,
        ]));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function nonTrueMarkers(): iterable
    {
        yield 'false'          => [false];
        yield 'null'           => [null];
        yield 'the string yes' => ['yes'];
        yield 'the integer 1'  => [1];
    }

    #[DataProvider('nonTrueMarkers')]
    public function testAMarkerThatIsNotBooleanTrueFallsBackToThePackage(mixed $marker): void
    {
        $state = $this->stateFor(['license_is_demo' => $marker]);

        self::assertTrue($state->valid, 'A record is never refused over this field.');
        self::assertFalse($state->isDemo);
        self::assertSame('Pro', $this->render($state));
    }

    public function testARecordWithoutTheKeyBehavesExactlyAsItDidBefore(): void
    {
        $state = $this->stateFor([]);

        self::assertArrayNotHasKey('license_is_demo', $this->factory->payload());
        self::assertTrue($state->valid);
        self::assertTrue($state->isPaid());
        self::assertSame('pro', $state->package);
        self::assertFalse($state->isDemo);
    }

    public function testAnUnknownPackageCodeClaimsNothingMoreThanFree(): void
    {
        self::assertSame('Free', $this->labelFor(['license_package' => 'enterprise']));
    }

    public function testTheTranslatedValueIsRenderedAsWrittenAndNeverUppercased(): void
    {
        $state = $this->stateFor(['license_package' => 'free']);

        self::assertSame('Kostenlos', $this->render($state, ['fi_lic_pkg_free' => 'Kostenlos']));
    }

    public function testTheDemoLabelChangesNoEntitlement(): void
    {
        // A demo is a time-limited Pro. The row says Demo; the gate still says paid.
        $state = $this->stateFor(['license_is_demo' => true]);

        self::assertSame('Demo', $this->render($state));
        self::assertTrue($state->isPaid());
        self::assertFalse($state->isFree());
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function labelFor(array $overrides): string
    {
        return $this->render($this->stateFor($overrides));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function stateFor(array $overrides): EditionState
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(['example.com']);

        $stack = new RequestStack();
        $stack->push(Request::create('https://example.com/contao'));

        $router = $this->createMock(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext(host: 'localhost'));

        $resolver = new EditionResolver(
            new EditionRecordStore($this->projectDir),
            new CanonicalForm(),
            $this->factory->anchors(),
            new HostInventory($connection, $stack, $router),
        );

        return $resolver->evaluate($this->factory->record($overrides));
    }

    /**
     * The private display resolver, reached without the backend collaborators the section itself
     * needs: it reads the state and the labels and nothing else.
     *
     * @param array<string, mixed> $labels
     */
    private function render(EditionState $state, array $labels = []): string
    {
        $listener = (new \ReflectionClass(SettingsPanelListener::class))->newInstanceWithoutConstructor();
        $method   = new \ReflectionMethod(SettingsPanelListener::class, 'packageLabel');

        return (string) $method->invoke($listener, $state, $labels);
    }
}

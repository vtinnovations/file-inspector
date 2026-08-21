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
use Vtinnovations\FileInspector\Service\EntitlementDeniedException;
use Vtinnovations\FileInspector\Service\EntitlementPolicy;
use Vtinnovations\FileInspector\Tests\Support\BuildsEditionStack;
use Vtinnovations\FileInspector\Tests\Support\EditionStack;

/**
 * Everything is locked by default, and each capability is asked for separately.
 */
final class EntitlementPolicyTest extends TestCase
{
    use BuildsEditionStack;

    private const PAID_CAPABILITIES = [
        EntitlementPolicy::DEEP_SCAN,
        EntitlementPolicy::BACKGROUND,
        EntitlementPolicy::CLEANUP,
        EntitlementPolicy::RULES,
        EntitlementPolicy::HISTORY,
        EntitlementPolicy::MINIFY,
        EntitlementPolicy::IMAGE_OPTIMIZATION,
    ];

    private ?EditionStack $stack = null;

    protected function tearDown(): void
    {
        $this->stack?->cleanUp();
    }

    public function testNothingIsAllowedWithoutARecord(): void
    {
        $policy = $this->policy();

        self::assertFalse($policy->allowsInspection());

        foreach (self::PAID_CAPABILITIES as $capability) {
            self::assertFalse($policy->allows($capability), $capability);
        }
    }

    public function testAFreeRecordUnlocksInspectionOnly(): void
    {
        $policy = $this->policy(['license_package' => 'free']);

        self::assertTrue($policy->allowsInspection());

        foreach (self::PAID_CAPABILITIES as $capability) {
            self::assertFalse($policy->allows($capability), $capability);
        }
    }

    public function testAPaidRecordUnlocksEverything(): void
    {
        $policy = $this->policy(['license_package' => 'pro']);

        self::assertTrue($policy->allowsInspection());

        foreach (self::PAID_CAPABILITIES as $capability) {
            self::assertTrue($policy->allows($capability), $capability);
        }
    }

    public function testAnExpiredPaidRecordFallsBackToNothingRatherThanStayingPaid(): void
    {
        $policy = $this->policy(['license_expires_at' => time() - 60, 'free_available' => false]);

        self::assertFalse($policy->allowsInspection());
        self::assertFalse($policy->allowsCleanup());
    }

    public function testAnExpiredPaidRecordWithSignedFreeAvailableUnlocksInspectionOnly(): void
    {
        $policy = $this->policy(['license_expires_at' => time() - 60, 'free_available' => true]);

        self::assertTrue($policy->allowsInspection());

        foreach (self::PAID_CAPABILITIES as $capability) {
            self::assertFalse($policy->allows($capability), $capability);
        }
    }

    public function testAnUnknownCapabilityIsRefused(): void
    {
        self::assertFalse($this->policy(['license_package' => 'pro'])->allows('invent-your-own'));
    }

    public function testRequireThrowsAtTheBoundary(): void
    {
        $this->expectException(EntitlementDeniedException::class);

        $this->policy(['license_package' => 'free'])->mustAllow(EntitlementPolicy::CLEANUP);
    }

    public function testTheRefusalBodyIsGeneric(): void
    {
        $refusal = $this->policy()->refusal(true);

        self::assertFalse($refusal['success']);
        self::assertSame('edition', $refusal['reason']);
        self::assertStringNotContainsString('domain', strtolower((string) $refusal['error']));
    }

    /**
     * @param array<string, mixed>|null $record
     */
    private function policy(?array $record = null): EntitlementPolicy
    {
        $stack       = $this->buildStack();
        $this->stack = $stack;

        if (null !== $record) {
            $stack->store->replace($stack->factory->record($record), null, static fn (): bool => true);
        }

        return $stack->policy;
    }
}

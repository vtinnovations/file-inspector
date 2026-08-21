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

namespace Vtinnovations\FileInspector\Service;

use Vtinnovations\FileInspector\Dto\EditionState;

/**
 * What this installation may do, capability by capability.
 *
 * The answer comes entirely from the signed record — no network call, no cached verdict, nothing a
 * site owner can edit into a "yes" — and everything is locked by default. The shared
 * {@see EditionState} is immutable input, not a switch: each protected operation asks its own
 * question at its own boundary, so removing any single check does not open the rest.
 *
 * The user interface also hides what is locked. That is courtesy; this is the gate.
 */
final class EntitlementPolicy
{
    /** Capability codes, used for messaging and for the boundary checks in the services. */
    public const INSPECTION  = 'inspection';
    public const DEEP_SCAN   = 'deep_scan';
    public const BACKGROUND  = 'background_scanning';
    public const CLEANUP     = 'cleanup';
    public const RULES       = 'rule_management';
    public const HISTORY     = 'history_management';
    public const MINIFY      = 'minify';
    public const IMAGE_OPTIMIZATION = 'image_optimization';

    public function __construct(private readonly EditionResolver $resolver)
    {
    }

    public function state(): EditionState
    {
        return $this->resolver->state();
    }

    /** Re-reads the record from disk. Call after it has been replaced. */
    public function reset(): void
    {
        $this->resolver->reset();
    }

    /** Any valid record, free or paid: the module renders and a Normal scan may run. */
    public function allowsInspection(): bool
    {
        return $this->state()->valid;
    }

    public function allowsDeepScan(): bool
    {
        $state = $this->state();

        return $state->valid && $state->isPaid();
    }

    public function allowsBackgroundScanning(): bool
    {
        $state = $this->state();

        return $state->valid && $state->isPaid();
    }

    public function allowsCleanup(): bool
    {
        $state = $this->state();

        return $state->valid && $state->isPaid();
    }

    public function allowsRuleManagement(): bool
    {
        $state = $this->state();

        return $state->valid && $state->isPaid();
    }

    public function allowsHistoryManagement(): bool
    {
        $state = $this->state();

        return $state->valid && $state->isPaid();
    }

    public function allowsMinify(): bool
    {
        $state = $this->state();

        return $state->valid && $state->isPaid();
    }

    public function allowsImageOptimization(): bool
    {
        $state = $this->state();

        return $state->valid && $state->isPaid();
    }

    /** True when a capability is granted, by its code. */
    public function allows(string $capability): bool
    {
        return match ($capability) {
            self::INSPECTION => $this->allowsInspection(),
            self::DEEP_SCAN  => $this->allowsDeepScan(),
            self::BACKGROUND => $this->allowsBackgroundScanning(),
            self::CLEANUP    => $this->allowsCleanup(),
            self::RULES      => $this->allowsRuleManagement(),
            self::HISTORY    => $this->allowsHistoryManagement(),
            self::MINIFY     => $this->allowsMinify(),
            self::IMAGE_OPTIMIZATION => $this->allowsImageOptimization(),
            default          => false,
        };
    }

    /**
     * The boundary check itself. Services call this immediately before doing the protected work,
     * whatever checked before them.
     */
    public function mustAllow(string $capability): void
    {
        if (!$this->allows($capability)) {
            throw new EntitlementDeniedException($capability, self::INSPECTION !== $capability);
        }
    }

    /**
     * The body of a refusal, for AJAX callers.
     *
     * Deliberately generic and identical in shape whatever the internal reason was.
     *
     * @return array<string, mixed>
     */
    public function refusal(bool $paidRequired): array
    {
        return [
            'success'  => false,
            'reason'   => $paidRequired ? 'edition' : 'no_edition',
            'error'    => $paidRequired
                ? 'This feature requires a Pro license. Upgrade at v-t.one.'
                : 'This plugin requires a license. Get your free license at v-t.one.',
            'error_de' => $paidRequired
                ? 'Diese Funktion erfordert eine Pro-Lizenz. Jetzt upgraden unter v-t.one.'
                : 'Dieses Plugin benötigt eine Lizenz. Holen Sie sich Ihre kostenlose Lizenz unter v-t.one.',
            'cta_url'  => 'https://www.' . 'v-t' . '.one',
        ];
    }
}

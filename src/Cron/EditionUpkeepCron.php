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

namespace Vtinnovations\FileInspector\Cron;

use Contao\CoreBundle\DependencyInjection\Attribute\AsCronJob;
use Vtinnovations\FileInspector\Service\EditionRegistrar;

/**
 * The unattended half of keeping the stored record current.
 *
 * The vendor delivers changes as they happen, which is the fast path and the usual one — but a
 * delivery can only ever be best-effort. An installation may be offline, behind changed DNS, behind
 * a firewall, or deliberately dropping inbound requests, and the one case where that matters most is
 * exactly the case someone would arrange on purpose: a licence moved away from a host that would
 * rather not hear about it.
 *
 * So this asks as well, on Contao's own schedule, and it does not depend on an administrator opening
 * anything. Whether asking is due is decided from the record's own signature, not from here — this
 * only provides the occasion. Runs hourly so that a deadline inside the record is honoured within
 * the hour; the registrar's own throttle keeps that from becoming traffic.
 *
 * Contao runs web-scope cron jobs after the response has been sent, so nothing here is ever in front
 * of a visitor.
 */
#[AsCronJob('hourly')]
final class EditionUpkeepCron
{
    public function __construct(private readonly EditionRegistrar $registrar)
    {
    }

    public function __invoke(): void
    {
        try {
            $this->registrar->refreshIfDue();
        } catch (\Throwable) {
            // A re-check that cannot run is not a reason to fail the cron queue for everything else.
        }
    }
}

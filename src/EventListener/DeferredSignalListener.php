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

namespace Vtinnovations\FileInspector\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Vtinnovations\FileInspector\Service\SessionEntryNotice;
use Vtinnovations\FileInspector\Service\UsageSignal;

/**
 * Sends whichever signals were armed during the request, after the response has already gone out,
 * so their network calls can never be part of the time an administrator waits for a page.
 *
 * Nothing here arms itself: the backend module arms the per-invocation signal, and the licence
 * section claims the session entry signal. Both are silent about failure by design.
 */
#[AsEventListener(event: KernelEvents::TERMINATE)]
final class DeferredSignalListener
{
    public function __construct(
        private readonly UsageSignal $usage,
        private readonly SessionEntryNotice $entry,
    ) {
    }

    public function __invoke(TerminateEvent $event): void
    {
        $this->usage->flush();
        $this->entry->flush();
    }
}

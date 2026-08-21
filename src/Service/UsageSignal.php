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

use Vtinnovations\FileInspector\Dto\EditionProfile;

/**
 * The per-invocation signal: one fire-and-forget POST telling the vendor that this product ran on
 * this domain.
 *
 * Exactly two fields are transmitted, and nothing else:
 *
 *     {"project": "File Inspector", "domain": "example.com"}
 *
 * No key, no payload, no hashes, no visitor data. It is a usage signal, not a check: the signed
 * record decides what works, and this call cannot change that outcome however it ends.
 *
 * Armed by the backend module, sent once per invocation, and deferred to kernel.terminate so it is
 * never part of the time an administrator waits for a page.
 */
final class UsageSignal
{
    private bool $armed      = false;
    private bool $dispatched = false;

    public function __construct(
        private readonly SignalTransport $transport,
        private readonly HostInventory $hosts,
        private readonly EditionResolver $resolver,
    ) {
    }

    /** Marks this invocation as one that should signal. Calling it repeatedly still sends once. */
    public function arm(): void
    {
        $this->armed = true;
    }

    /** Sends the pending signal, if there is one. Safe to call unconditionally. */
    public function flush(): void
    {
        if (!$this->armed || $this->dispatched) {
            return;
        }

        $this->dispatched = true;

        // The served host when it is one this installation declares, otherwise the host the record
        // was actually matched against — never an arbitrary Host header.
        $current   = $this->hosts->current();
        $configured = $this->hosts->configured();
        $domain    = null !== $current && \in_array($current, $configured, true)
            ? $current
            : $this->resolver->state()->matchedDomain;

        if ('' === $domain) {
            return;
        }

        $this->transport->post(['project' => EditionProfile::PROJECT, 'domain' => $domain]);
    }
}

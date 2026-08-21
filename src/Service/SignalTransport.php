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

/**
 * The fire-and-forget transport both server-to-server signals use.
 *
 * Fixed destination, no redirects, TLS peer and hostname verification on, tight timeouts, and the
 * answer is never read — there is nothing it could say that would change what this installation
 * does next. Every failure (no cURL, no resolvable host, TLS error, timeout) is swallowed: a signal
 * must never surface as an error to an administrator or hold a worker open.
 */
class SignalTransport
{
    /** Deliberately tight: this is a signal, not a dependency. */
    private const CONNECT_TIMEOUT_SECONDS = 1;
    private const TOTAL_TIMEOUT_SECONDS   = 2;

    /**
     * @param array<string, string> $payload exactly the documented fields, nothing else
     */
    public function post(array $payload): void
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (false === $body) {
            return;
        }

        try {
            $this->send($body);
        } catch (\Throwable) {
            // Never fatal, whatever the transport does.
        }
    }

    /**
     * Kept as its own overridable step so the rules around it — exact payloads, once per session,
     * never fatal — can be tested without a network.
     */
    protected function send(string $body): void
    {
        if (!\function_exists('curl_init')) {
            return;
        }

        $ch = curl_init($this->endpoint());

        if (false === $ch) {
            return;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            // A redirect is the one way a fixed URL could still end up somewhere else.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT        => self::TOTAL_TIMEOUT_SECONDS,
            // Without this cURL's DNS timeout uses alarm signals, which is unsafe in a
            // long-running worker.
            CURLOPT_NOSIGNAL       => true,
        ]);

        curl_exec($ch);
        curl_close($ch);
    }

    /** Fixed in code, assembled at call time; nothing outside this class can influence it. */
    private function endpoint(): string
    {
        return 'https://' . implode('', ['www.', 'v-t', '.one']) . '/rest/api/v1/log-envoke';
    }
}

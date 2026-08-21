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

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;

/**
 * Which hostnames this installation is actually configured to answer under, and which one a
 * verification request should name.
 *
 * The inventory comes from Contao configuration — the `dns` value of every root page, plus the
 * router's configured request context — and never from a request header a caller controls. The
 * served host is taken from Symfony's request, which applies the trusted-proxy and trusted-host
 * settings; without those configured a reverse proxy could otherwise present any Host it liked.
 *
 * Comparison is exact, always. `example.com`, `www.example.com` and `shop.example.com` are three
 * different identities: no suffix matching, no `www` stripping, no collapsing to a registrable
 * domain, no alias or CNAME resolution. Normalisation may only change how a host is written, never
 * which host it is.
 */
final class HostInventory
{
    /** The router's default when nothing is configured; not a host anything can be bound to. */
    private const UNCONFIGURED_HOST = 'localhost';

    /** @var list<string>|null */
    private ?array $configured = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly RequestStack $requestStack,
        private readonly RouterInterface $router,
    ) {
    }

    /**
     * Representation-only normalisation: lowercase, one trailing dot removed, an explicit port
     * removed, IDN converted to its ASCII/Punycode form. Bare IP addresses are refused outright —
     * this product binds to hostnames, and an address is not one.
     */
    public function normalize(?string $value): ?string
    {
        $value = trim((string) $value);

        if ('' === $value) {
            return null;
        }

        if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $value)) {
            $value = 'http://' . $value;
        }

        $host = parse_url($value, PHP_URL_HOST);

        if (!\is_string($host) || '' === $host) {
            return null;
        }

        // parse_url leaves brackets on IPv6 literals; either way an address is not a hostname.
        $host = strtolower(trim($host, '[]'));

        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }

        if ('' === $host || false !== filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }

        if (preg_match('~[^\x20-\x7e]~', $host)) {
            if (!\function_exists('idn_to_ascii')) {
                return null;
            }

            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

            if (!\is_string($ascii) || '' === $ascii) {
                return null;
            }

            $host = strtolower($ascii);
        }

        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !str_contains($host, '.')) {
            return null;
        }

        return $host;
    }

    /**
     * The host currently being served, normalised, or null on the command line and behind a proxy
     * presenting something unusable.
     */
    public function current(): ?string
    {
        $request = $this->requestStack->getMainRequest();

        return null === $request ? null : $this->normalize($request->getHost());
    }

    /**
     * Every hostname this instance is configured for, sorted and unique.
     *
     * Global module: the union of all root-page domains, so one activation covers the instance. An
     * empty result means the installation has not declared a domain anywhere, and activation is
     * refused rather than falling back to whatever Host arrived — that fallback is exactly how a
     * copied installation would authorise itself.
     *
     * @return list<string>
     */
    public function configured(): array
    {
        if (null !== $this->configured) {
            return $this->configured;
        }

        $hosts = [];

        foreach ($this->rootDomains() as $dns) {
            $host = $this->normalize($dns);

            if (null !== $host) {
                $hosts[$host] = true;
            }
        }

        $contextHost = $this->normalize($this->router->getContext()->getHost());

        if (null !== $contextHost && self::UNCONFIGURED_HOST !== $contextHost) {
            $hosts[$contextHost] = true;
        }

        $list = array_keys($hosts);
        sort($list, SORT_STRING);

        return $this->configured = $list;
    }

    /**
     * The host to name in an activation or refresh request: the one being served when it is part of
     * the configured inventory, otherwise the primary configured domain. Null when nothing is
     * configured, which is a refusal rather than a guess.
     */
    public function verificationDomain(): ?string
    {
        $configured = $this->configured();

        if ([] === $configured) {
            return null;
        }

        $current = $this->current();

        if (null !== $current && \in_array($current, $configured, true)) {
            return $current;
        }

        return $this->primary() ?? $configured[0];
    }

    /**
     * Picks one host out of an authorised set deterministically, so a background job and the session
     * signal do not depend on whatever Host a later request happens to carry.
     *
     * @param list<string> $candidates already intersected with both the inventory and the signed set
     */
    public function preferred(array $candidates): string
    {
        if ([] === $candidates) {
            return '';
        }

        $current = $this->current();

        if (null !== $current && \in_array($current, $candidates, true)) {
            return $current;
        }

        $primary = $this->primary();

        if (null !== $primary && \in_array($primary, $candidates, true)) {
            return $primary;
        }

        sort($candidates, SORT_STRING);

        return $candidates[0];
    }

    /** The fallback root page's domain — Contao's own idea of the canonical host. */
    private function primary(): ?string
    {
        foreach ($this->rootDomains(true) as $dns) {
            $host = $this->normalize($dns);

            if (null !== $host) {
                return $host;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function rootDomains(bool $fallbackFirst = false): array
    {
        try {
            $sql = "SELECT dns FROM tl_page WHERE type = 'root' AND dns != ''";

            if ($fallbackFirst) {
                $sql .= ' ORDER BY fallback DESC, sorting ASC';
            }

            /** @var list<string> $rows */
            $rows = $this->connection->fetchFirstColumn($sql);

            return $rows;
        } catch (\Throwable) {
            // A fresh installation may not have the table yet. No configuration is not a licence
            // decision; the caller treats an empty inventory as "not configured".
            return [];
        }
    }
}

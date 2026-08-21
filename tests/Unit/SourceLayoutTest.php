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

namespace Vtinnovations\FileInspector\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The structural half of the protection, asserted rather than assumed.
 *
 * None of this makes distributed code impossible to read. What it does is remove the shortcuts: no
 * directory listing that names the subsystem, no one class holding the whole flow, no single
 * registration whose removal unlocks everything, and no log line that leaks packet material.
 */
final class SourceLayoutTest extends TestCase
{
    private const SRC = __DIR__ . '/../../src';

    /** Directory and namespace segments that would advertise the subsystem. */
    private const REVEALING_PATHS = [
        'Licensing', 'License', 'Licence', 'Protection', 'Integrity', 'AntiTamper', 'DRM', 'VtOne', 'VTone',
    ];

    /** Symbol names to avoid for private implementation. */
    private const REVEALING_SYMBOLS = [
        'LicenseManager', 'LicenceManager', 'LicenseValidator', 'LicenseService', 'LicenseRepository',
        'LicenseStateStore', 'LicenseIntegrityService', 'LicenseUpdaterController', 'TamperDetector',
        'AntiTamper', 'ExpectedMd5', 'ChecksumGuard', 'VtoneLogger', 'VtOneClient',
    ];

    /** Log context names that would carry packet material. */
    private const FORBIDDEN_LOG_KEYS = [
        'request_packet', 'response_packet', 'request_body', 'response_body', 'nonce',
        'license_payload_b64', 'license_md5', 'request_sha256', 'response_sha256',
        'licence_key_sha256', 'license_key_sha256', 'licence_key_length', 'license_key_length',
    ];

    public function testNoDirectoryOrNamespaceAdvertisesTheSubsystem(): void
    {
        foreach ($this->sourceFiles() as $file) {
            $relative = substr($file, \strlen(self::SRC) + 1);

            foreach (self::REVEALING_PATHS as $segment) {
                self::assertStringNotContainsString(
                    '/' . $segment . '/',
                    '/' . $relative,
                    sprintf('%s sits in a directory that names the subsystem.', $relative),
                );
            }
        }
    }

    public function testNoClassUsesARevealingName(): void
    {
        foreach ($this->sourceFiles() as $file) {
            $source = (string) file_get_contents($file);

            if (!preg_match('/^(?:final |abstract )?(?:readonly )?class (\w+)/m', $source, $match)) {
                continue;
            }

            self::assertNotContains($match[1], self::REVEALING_SYMBOLS, $file);
        }
    }

    public function testTheSensitiveFlowIsNotConcentratedInOneFile(): void
    {
        // Endpoint, key material, exact-byte digest, signature checking, host policy, request
        // authentication, persistence and the entitlement decision: no file may hold them all, and
        // no file may hold most of them.
        $marks = [
            'endpoint'    => '~v-t\W*\.?\W*one~i',
            'keys'        => '~PUBLICKEYBYTES|release_anchors~',
            'digest'      => '~\bmd5\(~',
            'signature'   => '~sodium_crypto_sign_verify_detached~',
            'hosts'       => '~license_domains~',
            'delivery'    => '~X-VT-Signature~',
            'persistence' => '~rename\(~',
            'entitlement' => '~allowsCleanup|allowsDeepScan~',
        ];

        foreach ($this->sourceFiles() as $file) {
            $source = (string) file_get_contents($file);
            $hits   = [];

            foreach ($marks as $name => $pattern) {
                if (preg_match($pattern, $source)) {
                    $hits[] = $name;
                }
            }

            self::assertLessThanOrEqual(
                3,
                \count($hits),
                sprintf('%s concentrates too much of the flow: %s', basename($file), implode(', ', $hits)),
            );
        }
    }

    public function testTheResponsibilitiesAreSpreadOverSeveralArchitecturalSeams(): void
    {
        $seams = [];

        foreach ($this->editionFiles() as $file) {
            $seams[] = explode('/', substr($file, \strlen(self::SRC) + 1))[0];
        }

        self::assertGreaterThanOrEqual(
            4,
            \count(array_unique($seams)),
            'The flow should not live in one layer: ' . implode(', ', array_unique($seams)),
        );
    }

    public function testNoLoggerCallCarriesPacketMaterial(): void
    {
        $calls = 0;

        foreach ($this->sourceFiles() as $file) {
            $source = (string) file_get_contents($file);

            // Every logger call in the package, with whatever context array it passes.
            preg_match_all('~logger\??->(?:log|debug|info|notice|warning|error|critical|alert|emergency)\((.*?)\);~s', $source, $matches);

            foreach ($matches[1] as $call) {
                ++$calls;

                foreach ([...self::FORBIDDEN_LOG_KEYS, 'license_key', 'licence_key', 'key'] as $key) {
                    self::assertDoesNotMatchRegularExpression(
                        "~'" . $key . "'\\s*=>~",
                        $call,
                        sprintf('%s appears to log %s.', basename($file), $key),
                    );
                }
            }
        }

        self::assertGreaterThan(0, $calls, 'The scan found no logger calls at all — the pattern is wrong.');
    }

    public function testNoPacketHandlingComponentLogsAnExceptionObject(): void
    {
        // A trace carries internal paths, and an exception message can carry a remote error body.
        foreach ($this->packetFiles() as $file) {
            self::assertStringNotContainsString(
                "'exception' =>",
                (string) file_get_contents($file),
                basename($file) . ' logs an exception object.',
            );
        }
    }

    public function testNoDynamicExecutionOrSelfModificationExists(): void
    {
        foreach ($this->sourceFiles() as $file) {
            $source = (string) file_get_contents($file);

            foreach (['eval(', 'create_function(', 'assert(', 'proc_open(', 'shell_exec('] as $construct) {
                self::assertStringNotContainsString($construct, $source, basename($file));
            }
        }
    }

    /**
     * The files that carry part of the edition flow, wherever they live.
     *
     * @return list<string>
     */
    private function editionFiles(): array
    {
        $pattern = '~license_domains|sodium_crypto_sign_verify_detached|X-VT-Signature|release_anchors'
            . '|EditionRecordStore|EditionProfile|EntitlementPolicy|ExchangeJournal~';

        return array_values(array_filter(
            $this->sourceFiles(),
            static fn (string $file): bool => 1 === preg_match($pattern, (string) file_get_contents($file)),
        ));
    }

    /**
     * The components that actually touch packets, keys or stored state — as opposed to those that
     * merely ask the policy a question.
     *
     * @return list<string>
     */
    private function packetFiles(): array
    {
        $pattern = '~license_domains|sodium_crypto_sign_verify_detached|X-VT-Signature|release_anchors'
            . '|license_payload_b64|class (EditionRecordStore|ExchangeJournal|EditionRegistrar|VendorExchange'
            . '|SignalTransport|UsageSignal|SessionEntryNotice|RecordDeliveryController)~';

        return array_values(array_filter(
            $this->sourceFiles(),
            static fn (string $file): bool => 1 === preg_match($pattern, (string) file_get_contents($file)),
        ));
    }

    /** @return list<string> */
    private function sourceFiles(): array
    {
        $files    = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC, \FilesystemIterator::SKIP_DOTS));

        /** @var \SplFileInfo $info */
        foreach ($iterator as $info) {
            if ('php' === $info->getExtension()) {
                $files[] = $info->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}

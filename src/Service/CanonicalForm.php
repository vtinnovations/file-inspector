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
 * Rebuilds the exact bytes the vendor signed, so a detached Ed25519 signature can be checked here.
 *
 * This is `vt-one/canonical-json-v1` and it MUST stay byte-for-byte identical to the signing side.
 * If the two ever drift, every record fails verification. The rules:
 *
 *   1. The `signature` key is removed first, so nothing ever signs itself.
 *   2. Object keys sorted ascending bytewise, recursively.
 *   3. Lists keep their given order — the vendor canonicalises and sorts `license_domains` before
 *      signing, so re-sorting here would silently repair a tampered list instead of rejecting it.
 *   4. json_encode with JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, never pretty-printed.
 *   5. Scalar types are preserved exactly: false is not "false", null is not 0.
 */
final class CanonicalForm
{
    /**
     * The bytes that were signed: everything except `signature`.
     *
     * @param array<string, mixed> $payload
     */
    public function signedBytes(array $payload): string
    {
        unset($payload['signature']);

        return $this->encode($payload);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function encode(array $data): string
    {
        return json_encode(
            $this->normalize($data),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }

    private function normalize(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn ($item): mixed => $this->normalize($item), $value);
        }

        ksort($value, SORT_STRING);

        return array_map(fn ($item): mixed => $this->normalize($item), $value);
    }
}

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

namespace Vtinnovations\FileInspector\DependencyInjection;

use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Vtinnovations\FileInspector\Service\ReleaseAnchors;

/**
 * Wires the bundle and assembles the verification material this release is pinned to.
 *
 * The material lives here rather than beside the code that uses it: reassembly happens once, at
 * container build time, and the result is a container parameter like any other. Splitting it also
 * keeps a single readable public-key literal out of the shipped artefact.
 *
 * The reassembled bytes are checked against their approved SHA-256 fingerprint and the container
 * build fails if they do not match, so an artefact can never ship with an empty, truncated or
 * placeholder set — that is the one failure mode which would otherwise look like a bad key rather
 * than a broken build.
 */
class FileInspectorExtension extends Extension
{
    /**
     * Approved verification material, in reversed fragments.
     *
     * `id` is the selector the vendor names in a packet. The second selector is the same key's
     * SHA-256 fingerprint prefix, which earlier packets used as the id; both resolve to the same
     * approved bytes, so a rotation of the naming scheme is not a lockout.
     */
    private const ANCHORS = [
        [
            'id'          => 'vtone-2026a',
            'aliases'     => ['edcd614e70c59ce0'],
            'algorithm'   => 'ed25519',
            'fragments'   => ['VUF66+mgllq', 'GFCI86O3JFB', 'fMj9+Rd73b8', '=EgySp/4+1r'],
            'fingerprint' => 'edcd614e70c59ce092ee08b2541b2aa226598dcf721e3ef36e8bfd7a6ea38316',
            'purposes'    => [ReleaseAnchors::PURPOSE_RECORD, ReleaseAnchors::PURPOSE_ENVELOPE, ReleaseAnchors::PURPOSE_REQUEST],
            'from'        => 0,
            'until'       => null,
        ],
    ];

    public function load(array $configs, ContainerBuilder $container): void
    {
        $container->setParameter('fi.release_anchors', $this->anchors());

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../../config'));
        $loader->load('services.yaml');
    }

    /**
     * @return list<array{id: string, aliases: list<string>, algorithm: string, key: string,
     *                    fingerprint: string, purposes: list<string>, from: int, until: int|null}>
     */
    private function anchors(): array
    {
        $anchors = [];

        foreach (self::ANCHORS as $anchor) {
            $encoded = implode('', array_map(strrev(...), $anchor['fragments']));
            $raw     = base64_decode($encoded, true);

            if (false === $raw || !hash_equals(hash('sha256', $raw), $anchor['fingerprint'])) {
                throw new \LogicException(sprintf(
                    'File Inspector: verification material for "%s" did not reassemble to its approved fingerprint.',
                    $anchor['id'],
                ));
            }

            unset($anchor['fragments']);
            $anchors[] = ['key' => $encoded] + $anchor;
        }

        if ([] === $anchors) {
            throw new \LogicException('File Inspector: no verification material is pinned in this build.');
        }

        return $anchors;
    }
}

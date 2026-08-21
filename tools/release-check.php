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

/*
 * Release gate for the distributable package.
 *
 * Two jobs, both of which must pass before an artefact is published:
 *
 *   1. The pinned verification material reassembles, matches its approved fingerprint and resolves
 *      through the same code the runtime uses. An artefact that ships with an empty, truncated or
 *      placeholder set cannot verify a single response, and that failure looks like a bad licence
 *      rather than a broken build — which is exactly why it is caught here.
 *   2. A SHA-256 manifest of the security-relevant files is written, so a deployed copy can be
 *      compared against what was published.
 *
 * Private symbols are deliberately not renamed. This is a Composer package whose class names are
 * part of PSR-4 autoloading, the service container, Contao's DCA callbacks and its plugin contract;
 * renaming them would break the framework contract rather than harden anything. The endpoints and
 * the key material are split and reassembled at call time instead.
 *
 * Usage: php tools/release-check.php [--manifest=build/release-manifest.sha256]
 */

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Vtinnovations\FileInspector\DependencyInjection\FileInspectorExtension;
use Vtinnovations\FileInspector\Service\ReleaseAnchors;

$root = \dirname(__DIR__);

if (!is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "Dependencies are not installed; run composer install in the build environment first.\n");
    exit(2);
}

require $root . '/vendor/autoload.php';

$manifestPath = $root . '/build/release-manifest.sha256';

foreach (\array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--manifest=')) {
        $manifestPath = substr($argument, 11);
    }
}

$failures = [];

// ── 1. Verification material ─────────────────────────────────────────────────

try {
    $container = new ContainerBuilder();
    (new FileInspectorExtension())->load([], $container);

    /** @var list<array<string, mixed>> $declared */
    $declared = $container->getParameter('fi.release_anchors');
    $anchors  = new ReleaseAnchors($declared);

    if ($anchors->isEmpty()) {
        $failures[] = 'The pinned verification material is empty or structurally invalid.';
    }

    foreach ($declared as $anchor) {
        $id  = (string) $anchor['id'];
        $key = $anchors->find($id, (string) $anchor['algorithm'], ReleaseAnchors::PURPOSE_RECORD);

        if (null === $key) {
            $failures[] = sprintf('Anchor "%s" does not resolve through the runtime lookup.', $id);
            continue;
        }

        if (isset($anchor['fingerprint']) && !hash_equals(hash('sha256', $key), (string) $anchor['fingerprint'])) {
            $failures[] = sprintf('Anchor "%s" does not match its approved fingerprint.', $id);
            continue;
        }

        printf("anchor %s: ed25519, %d bytes, fingerprint %s\n", $id, \strlen($key), substr(hash('sha256', $key), 0, 16));
    }
} catch (\Throwable $e) {
    $failures[] = 'The container could not assemble the verification material: ' . $e->getMessage();
}

// ── 2. Manifest ──────────────────────────────────────────────────────────────

$entries = [];

foreach (['src', 'config', 'contao/dca'] as $directory) {
    $path = $root . '/' . $directory;

    if (!is_dir($path)) {
        continue;
    }

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));

    /** @var SplFileInfo $file */
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }

        $relative           = substr($file->getPathname(), \strlen($root) + 1);
        $entries[$relative] = hash_file('sha256', $file->getPathname());
    }
}

ksort($entries);

if ([] === $entries) {
    $failures[] = 'No files were found to write a manifest for.';
}

if ([] !== $failures) {
    fwrite(STDERR, "Release check failed:\n");

    foreach ($failures as $failure) {
        fwrite(STDERR, '  - ' . $failure . "\n");
    }

    exit(1);
}

if (!is_dir(\dirname($manifestPath)) && !mkdir(\dirname($manifestPath), 0755, true) && !is_dir(\dirname($manifestPath))) {
    fwrite(STDERR, "The manifest directory could not be created.\n");
    exit(2);
}

$lines = '';

foreach ($entries as $relative => $digest) {
    $lines .= $digest . '  ' . $relative . "\n";
}

file_put_contents($manifestPath, $lines);

printf("manifest: %d files -> %s\n", \count($entries), $manifestPath);
print "release check passed\n";

exit(0);

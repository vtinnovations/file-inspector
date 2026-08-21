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

namespace Vtinnovations\FileInspector\Tests\Support;

use Psr\Log\AbstractLogger;

/**
 * Keeps every record so a test can assert what did — and above all did not — reach the log.
 */
final class CapturingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    /** Everything that was logged, flattened, so a substring search covers messages and contexts. */
    public function dump(): string
    {
        return (string) json_encode($this->records);
    }

    /** @return list<string> */
    public function contextKeys(): array
    {
        $keys = [];

        foreach ($this->records as $record) {
            foreach (array_keys($record['context']) as $key) {
                $keys[] = (string) $key;
            }
        }

        return array_values(array_unique($keys));
    }
}

<?php

declare(strict_types=1);

namespace PhrameCms\Config;

final class ConfigDiffer
{
    /**
     * Computes a deterministic {@see ConfigDiff} between two configuration maps.
     *
     * @param array<string, array<string, mixed>> $before
     * @param array<string, array<string, mixed>> $after
     */
    public function diff(array $before, array $after): ConfigDiff
    {
        $names = array_unique([
            ...array_keys($before),
            ...array_keys($after),
        ]);
        sort($names, SORT_STRING);

        $created = [];
        $updated = [];
        $deleted = [];

        foreach ($names as $name) {
            $beforeData = $before[$name] ?? null;
            $afterData = $after[$name] ?? null;

            if ($beforeData === null) {
                if ($afterData !== null) {
                    $created[] = new ConfigChange(
                        name: $name,
                        before: null,
                        after: Canonicalizer::canonicalizeObject($afterData),
                    );
                }
            } elseif ($afterData === null) {
                $deleted[] = new ConfigChange(
                    name: $name,
                    before: Canonicalizer::canonicalizeObject($beforeData),
                    after: null,
                );
            } else {
                $canonicalBefore = Canonicalizer::canonicalizeObject($beforeData);
                $canonicalAfter = Canonicalizer::canonicalizeObject($afterData);

                if ($canonicalBefore !== $canonicalAfter) {
                    $updated[] = new ConfigChange(
                        name: $name,
                        before: $canonicalBefore,
                        after: $canonicalAfter,
                    );
                }
            }
        }

        return new ConfigDiff(
            created: $created,
            updated: $updated,
            deleted: $deleted,
        );
    }
}

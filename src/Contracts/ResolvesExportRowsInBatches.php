<?php

declare(strict_types = 1);

namespace SineMacula\Exporter\Contracts;

use Illuminate\Http\Request;

/**
 * Resolves export rows in batches contract.
 *
 * Implemented by a JsonResource that can load data for many records in one
 * call. The hierarchical formats hand it up to a chunk of resources at a time
 * instead of resolving each alone.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
interface ResolvesExportRowsInBatches
{
    /**
     * Resolve each resource as its own resolve() would, in the given order.
     *
     * @param  non-empty-list<static>  $resources
     * @param  \Illuminate\Http\Request  $request
     * @return list<array<array-key, mixed>>
     */
    public static function resolveExportRows(array $resources, Request $request): array;
}

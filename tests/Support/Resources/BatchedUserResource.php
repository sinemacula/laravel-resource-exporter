<?php

declare(strict_types = 1);

namespace Tests\Support\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use SineMacula\Exporter\Contracts\ResolvesExportRowsInBatches;
use SineMacula\Exporter\Http\Concerns\RespondsWithExports;

/**
 * Resource that resolves its export rows in batches, recording each one.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
final class BatchedUserResource extends JsonResource implements ResolvesExportRowsInBatches
{
    use RespondsWithExports;

    /** @var list<list<mixed>> The identifiers of each batch resolved */
    private static array $batches = [];

    /** @var int How many rows to leave out of each batch */
    private static int $dropped = 0;

    /**
     * Forget the recorded batches, and leave rows out of each one to come.
     *
     * @param  int  $dropped
     * @return void
     */
    public static function record(int $dropped = 0): void
    {
        self::$batches = [];
        self::$dropped = $dropped;
    }

    /**
     * Return the identifiers of each batch resolved.
     *
     * @return list<list<mixed>>
     */
    public static function batches(): array
    {
        return self::$batches;
    }

    /**
     * Resolve each resource, recording the batch.
     *
     * @param  non-empty-list<static>  $resources
     * @param  \Illuminate\Http\Request  $request
     * @return list<array<array-key, mixed>>
     */
    #[\Override]
    public static function resolveExportRows(array $resources, Request $request): array
    {
        self::$batches[] = array_map(static fn (self $resource): mixed => data_get($resource->resource, 'id'), $resources);

        $rows = array_map(static fn (self $resource): array => $resource->resolve($request), $resources);

        return array_slice($rows, self::$dropped);
    }

    /**
     * Transform the resource into its JSON representation.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array<string, mixed>
     */
    #[\Override]
    public function toArray(Request $request): array
    {
        return ['id' => data_get($this->resource, 'id')];
    }
}

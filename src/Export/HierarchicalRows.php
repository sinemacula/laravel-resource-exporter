<?php

declare(strict_types = 1);

namespace SineMacula\Exporter\Export;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use SineMacula\Exporter\Contracts\ResolvesExportRowsInBatches;
use SineMacula\Exporter\Contracts\Source;

/**
 * Hierarchical row resolver.
 *
 * Lazily resolves each domain item streamed by a Source into the hierarchical
 * array shape the JSON, NDJSON and XML writers consume, applying the resource's
 * request-aware accessors. An item that is already a resource resolves itself;
 * a raw domain item is wrapped in the configured resource class first, so the
 * fluent builder can drive a hierarchical export from a query or a collection.
 * Consecutive resources of one class that resolves its rows in batches are
 * resolved together, up to the batch size.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
final readonly class HierarchicalRows
{
    /** The most resources resolved together when the caller sets no chunk size */
    public const int BATCH_SIZE = 1000;

    /**
     * Create a new hierarchical row resolver.
     *
     * @param  class-string<\Illuminate\Http\Resources\Json\JsonResource>|null  $resourceClass
     * @param  int  $batchSize
     * @param  (\Closure(): bool)|null  $aborted
     */
    public function __construct(

        /** @var class-string<\Illuminate\Http\Resources\Json\JsonResource>|null The resource class wrapping raw items */
        private ?string $resourceClass,

        /** The most resources resolved together. */
        private int $batchSize = self::BATCH_SIZE,

        /** @var (\Closure(): bool)|null The signal that nobody is left to read the rows */
        private ?\Closure $aborted = null,
    ) {}

    /**
     * Resolve each source item to its hierarchical array, counting each row as
     * it is emitted.
     *
     * @param  \SineMacula\Exporter\Contracts\Source  $source
     * @param  \Illuminate\Http\Request  $request
     * @param  (\Closure(): void)|null  $count
     * @return \Generator<int, array<array-key, mixed>>
     */
    public function resolve(Source $source, Request $request, ?\Closure $count = null): \Generator
    {
        foreach ($this->batches($source) as $batch) {
            foreach ($this->resolveBatch($batch, $request) as $row) {

                if ($this->isAborted()) {
                    break 2;
                }

                $count?->__invoke();

                yield $row;
            }
        }
    }

    /**
     * Group the source items into the resources to resolve together.
     *
     * A resource that does not resolve in batches is always alone, so it stays
     * as lazy as the source.
     *
     * @param  \SineMacula\Exporter\Contracts\Source  $source
     * @return \Generator<int, non-empty-list<\Illuminate\Http\Resources\Json\JsonResource>>
     */
    private function batches(Source $source): \Generator
    {
        $batch = [];

        foreach ($source->rows() as $item) {

            $resource = $this->wrap($item);

            if ($batch !== [] && $batch[0]::class !== $resource::class) {
                yield $batch;

                $batch = [];
            }

            $batch[] = $resource;

            if ($resource instanceof ResolvesExportRowsInBatches && count($batch) < $this->batchSize) {
                continue;
            }

            yield $batch;

            $batch = [];
        }

        yield from $batch === [] ? [] : [$batch];
    }

    /**
     * Resolve a batch to one row per resource.
     *
     * @param  non-empty-list<\Illuminate\Http\Resources\Json\JsonResource>  $batch
     * @param  \Illuminate\Http\Request  $request
     * @return list<array<array-key, mixed>>
     *
     * @throws \LogicException
     */
    private function resolveBatch(array $batch, Request $request): array
    {
        // A batch may load remotely, so none is resolved for a client that left
        if ($this->isAborted()) {
            return [];
        }

        $first = $batch[0];

        if (!$first instanceof ResolvesExportRowsInBatches) {
            return [$first->resolve($request)];
        }

        /** @var non-empty-list<\Illuminate\Http\Resources\Json\JsonResource&\SineMacula\Exporter\Contracts\ResolvesExportRowsInBatches> $batch */
        $rows = $first::resolveExportRows($batch, $request);

        if (count($rows) !== count($batch)) {
            throw new \LogicException(sprintf('[%s] resolved %d export rows for %d resources.', $first::class, count($rows), count($batch)));
        }

        return $rows;
    }

    /**
     * Wrap a source item in the resource class, unless it is a resource.
     *
     * @param  mixed  $item
     * @return \Illuminate\Http\Resources\Json\JsonResource
     *
     * @throws \LogicException
     */
    private function wrap(mixed $item): JsonResource
    {
        if ($item instanceof JsonResource) {
            return $item;
        }

        if ($this->resourceClass === null) {
            throw new \LogicException('A resource class is required to export this subject as a hierarchical format.');
        }

        $class = $this->resourceClass;

        return new $class($item);
    }

    /**
     * Determine whether nobody is left to read the rows.
     *
     * @return bool
     */
    private function isAborted(): bool
    {
        return $this->aborted !== null && ($this->aborted)();
    }
}

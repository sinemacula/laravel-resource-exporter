<?php

declare(strict_types = 1);

namespace Tests\Unit\Export;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\Exporter\Contracts\Source;
use SineMacula\Exporter\Export\HierarchicalRows;
use Tests\Support\ArraySource;
use Tests\Support\Resources\BatchedUserResource;

/**
 * Tests the hierarchical row resolver.
 *
 * Lazily resolves each source item into the array shape the JSON, NDJSON and
 * XML writers consume: an item that is already a resource resolves itself; a
 * raw item is wrapped in the configured resource class first; and a raw item
 * with no resource class is a misconfiguration that throws. The count closure
 * fires once per item so a row count is reported without materialising the set.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(HierarchicalRows::class)]
final class HierarchicalRowsTest extends TestCase
{
    /**
     * Forget the batches recorded by an earlier test.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        BatchedUserResource::record();
    }

    /**
     * It resolves an item that is already a resource and counts it.
     *
     * @return void
     */
    public function testResolvesAResourceItem(): void
    {
        $count   = 0;
        $rows    = new HierarchicalRows(null);
        $source  = new ArraySource([new JsonResource(['id' => 1]), new JsonResource(['id' => 2])]);
        $request = Request::create('/');

        $resolved = iterator_to_array($rows->resolve($source, $request, static function () use (&$count): void {
            $count++;
        }), false);

        self::assertSame([['id' => 1], ['id' => 2]], $resolved);
        self::assertSame(2, $count);
    }

    /**
     * It wraps a raw item in the configured resource class.
     *
     * @return void
     */
    public function testWrapsARawItemInTheResourceClass(): void
    {
        $rows   = new HierarchicalRows(JsonResource::class);
        $source = new ArraySource([['name' => 'Ada']]);

        $resolved = iterator_to_array($rows->resolve($source, Request::create('/'), static fn (): null => null), false);

        self::assertSame([['name' => 'Ada']], $resolved);
    }

    /**
     * It throws when a raw item has no resource class to wrap it.
     *
     * @return void
     */
    public function testThrowsForARawItemWithoutAResourceClass(): void
    {
        $rows   = new HierarchicalRows(null);
        $source = new ArraySource([['name' => 'Ada']]);

        $this->expectException(\LogicException::class);

        iterator_to_array($rows->resolve($source, Request::create('/'), static fn (): null => null), false);
    }

    /**
     * It resolves a batching resource up to the batch size at a time, in order.
     *
     * @return void
     */
    public function testResolvesABatchingResourceInBatches(): void
    {
        $rows     = new HierarchicalRows(BatchedUserResource::class, 2);
        $source   = new ArraySource([['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4], ['id' => 5]]);
        $resolved = iterator_to_array($rows->resolve($source, Request::create('/')), false);

        self::assertSame([['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4], ['id' => 5]], $resolved);
        self::assertSame([[1, 2], [3, 4], [5]], BatchedUserResource::batches());
    }

    /**
     * It keeps the source order when resource classes are mixed.
     *
     * @return void
     */
    public function testAChangeOfResourceClassEndsTheBatch(): void
    {
        $rows   = new HierarchicalRows(BatchedUserResource::class);
        $source = new ArraySource([
            ['id' => 1],
            new BatchedUserResource(['id' => 2]),
            new JsonResource(['id' => 3]),
            new JsonResource(['id' => 4]),
            ['id' => 5],
        ]);

        $resolved = iterator_to_array($rows->resolve($source, Request::create('/')), false);

        self::assertSame([['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4], ['id' => 5]], $resolved);
        self::assertSame([[1, 2], [5]], BatchedUserResource::batches());
    }

    /**
     * It reads no further than the row asked for when a resource does not
     * resolve in batches.
     *
     * @return void
     */
    public function testAnOrdinaryResourceStaysLazy(): void
    {
        $read   = 0;
        $source = self::createStub(Source::class);

        $source->method('rows')->willReturnCallback(static function () use (&$read): \Generator {
            foreach ([1, 2, 3] as $id) {
                $read++;

                yield ['id' => $id];
            }
        });

        $rows = (new HierarchicalRows(JsonResource::class))->resolve($source, Request::create('/'));

        self::assertSame(['id' => 1], $rows->current());
        self::assertSame(1, $read);
    }

    /**
     * It counts a row as it is emitted, not as its batch is gathered.
     *
     * @return void
     */
    public function testCountsRowsAsTheyAreEmitted(): void
    {
        $counted = new \ArrayObject;
        $counts  = [];
        $source  = new ArraySource([['id' => 1], ['id' => 2], ['id' => 3]]);
        $rows    = (new HierarchicalRows(BatchedUserResource::class))->resolve($source, Request::create('/'), static fn () => $counted->append(true));

        foreach ($rows as $row) {
            $counts[] = [$row['id'], count($counted)];
        }

        self::assertSame([[1, 1], [2, 2], [3, 3]], $counts);
    }

    /**
     * It refuses a batch that does not resolve to one row per resource.
     *
     * @return void
     */
    public function testRefusesABatchOfAnotherSize(): void
    {
        BatchedUserResource::record(dropped: 1);

        $rows = (new HierarchicalRows(BatchedUserResource::class))->resolve(new ArraySource([['id' => 1], ['id' => 2]]), Request::create('/'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(sprintf('[%s] resolved 1 export rows for 2 resources.', BatchedUserResource::class));

        $rows->current();
    }

    /**
     * It resolves no batch once the client has gone.
     *
     * @return void
     */
    public function testResolvesNoBatchForAClientThatLeft(): void
    {
        $rows = new HierarchicalRows(BatchedUserResource::class, 2, static fn (): bool => true);

        self::assertSame([], iterator_to_array($rows->resolve(new ArraySource([['id' => 1]]), Request::create('/')), false));
        self::assertSame([], BatchedUserResource::batches());
    }

    /**
     * It resolves no later batch once a check has found the client gone.
     *
     * @return void
     */
    public function testDoesNotResumeAfterTheClientLeaves(): void
    {
        $checks = new \ArrayObject;
        $rows   = new HierarchicalRows(BatchedUserResource::class, 1, static function () use ($checks): bool {
            $checks->append(true);

            return count($checks) === 2;
        });

        self::assertSame([], iterator_to_array($rows->resolve(new ArraySource([['id' => 1], ['id' => 2]]), Request::create('/')), false));
        self::assertSame([[1]], BatchedUserResource::batches());
    }

    /**
     * It stops between the rows of a batch when the client leaves.
     *
     * @return void
     */
    public function testStopsWithinABatchWhenTheClientLeaves(): void
    {
        $emitted  = new \ArrayObject;
        $rows     = new HierarchicalRows(BatchedUserResource::class, 3, static fn (): bool => count($emitted) >= 2);
        $source   = new ArraySource([['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4]]);
        $resolved = iterator_to_array($rows->resolve($source, Request::create('/'), static fn () => $emitted->append(true)), false);

        self::assertSame([['id' => 1], ['id' => 2]], $resolved);
        self::assertSame([[1, 2, 3]], BatchedUserResource::batches());
    }
}

<?php

declare(strict_types = 1);

namespace Tests\Integration\Export;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\Exporter\Events\ExportCompleted;
use SineMacula\Exporter\Exceptions\NoTabularRepresentation;
use SineMacula\Exporter\Exceptions\RowLimitExceeded;
use SineMacula\Exporter\ResourceExport;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\ExporterTestCase;
use Tests\Support\Models\User;
use Tests\Support\Resources\BatchedUserResource;
use Tests\Support\Resources\PlainUserResource;
use Tests\Support\Resources\UserResource;

/**
 * Integration tests for the query-aware paginate-or-stream endpoint helper.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ResourceExport::class)]
final class ResourceExportTest extends ExporterTestCase
{
    /**
     * It returns a single paginated page of JSON for a JSON request.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testJsonRequestReturnsASinglePaginatedPage(): void
    {
        $this->seedUsers(25);

        $response = ResourceExport::forQuery(User::query(), UserResource::class)
            ->perPage(10)
            ->paginatedJsonOrStreamedExport($this->jsonRequest());

        self::assertSame(200, $response->getStatusCode());

        $payload = json_decode((string) $response->getContent(), true);

        self::assertIsArray($payload);
        self::assertIsArray($payload['data']);
        self::assertCount(10, $payload['data']);
        self::assertSame(25, $payload['meta']['total']);
    }

    /**
     * It negotiates against the container's request when none is passed.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testFallsBackToTheContainerRequest(): void
    {
        $this->seedUsers(3);

        self::assertNotNull($this->app);

        $this->app->instance('request', $this->exportRequest());

        $response = ResourceExport::forQuery(User::query(), UserResource::class)
            ->withoutAuthorization()
            ->paginatedJsonOrStreamedExport();

        self::assertInstanceOf(StreamedResponse::class, $response);
    }

    /**
     * It streams the full dataset - more rows than one page - for an export
     * request.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testExportRequestStreamsMoreThanOnePage(): void
    {
        $this->seedUsers(25);

        $response = ResourceExport::forQuery(User::query(), UserResource::class)
            ->perPage(10)
            ->chunk(10)
            ->withoutAuthorization()
            ->paginatedJsonOrStreamedExport($this->exportRequest());

        self::assertInstanceOf(StreamedResponse::class, $response);

        $lines = $this->dataLines($this->streamToString($response));

        self::assertGreaterThan(10, count($lines));
        self::assertCount(25, $lines);
    }

    /**
     * It rejects non-key ordering before building a streamed response.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testExportRequestRejectsNonKeyOrderingBeforeStreaming(): void
    {
        $this->seedUsers(5);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('score');

        $query = User::query();
        $query->orderBy('score', 'desc');

        ResourceExport::forQuery($query, UserResource::class)
            ->withoutAuthorization()
            ->paginatedJsonOrStreamedExport($this->exportRequest());
    }

    /**
     * It enforces the row cap before any bytes are streamed.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testRowCapIsEnforcedBeforeStreaming(): void
    {
        $this->seedUsers(5);

        try {
            ResourceExport::forQuery(User::query(), UserResource::class)
                ->maxRows(2)
                ->withoutAuthorization()
                ->paginatedJsonOrStreamedExport($this->exportRequest());
        } catch (RowLimitExceeded $exception) {
            self::assertSame(413, $exception->getStatusCode());

            return;
        }

        self::fail('The row cap should reject oversized exports before streaming.');
    }

    /**
     * It lifts the cap with unlimited().
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testUnlimitedLiftsTheCap(): void
    {
        $this->seedUsers(5);

        $response = ResourceExport::forQuery(User::query(), UserResource::class)
            ->maxRows(2)
            ->unlimited()
            ->withoutAuthorization()
            ->paginatedJsonOrStreamedExport($this->exportRequest());

        self::assertInstanceOf(StreamedResponse::class, $response);
        self::assertCount(5, $this->dataLines($this->streamToString($response)));
    }

    /**
     * It streams a large export at bounded peak memory.
     *
     * The keyset source hydrates one chunk at a time, so peak memory must not
     * scale with the row count. The ceiling is deliberately generous; if this
     * proves environment-flaky it may be marked skipped without affecting the
     * functional guarantees proven above.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testLargeExportStreamsAtBoundedPeakMemory(): void
    {
        $this->seedUsers(4000);

        $response = ResourceExport::forQuery(User::query(), UserResource::class)
            ->chunk(500)
            ->unlimited()
            ->withoutAuthorization()
            ->paginatedJsonOrStreamedExport($this->exportRequest());

        self::assertInstanceOf(StreamedResponse::class, $response);

        $before = memory_get_usage(true);
        memory_reset_peak_usage();

        $lines = $this->dataLines($this->streamToString($response));

        $delta = memory_get_peak_usage(true) - $before;

        self::assertCount(4000, $lines);
        self::assertLessThan(48 * 1024 * 1024, $delta, 'Streaming peak memory grew unexpectedly.');
    }

    /**
     * It resolves a batching resource once per chunk, not once per row, on a
     * full-query export.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testHierarchicalExportResolvesRowsPerChunk(): void
    {
        BatchedUserResource::record();

        $this->seedUsers(5);

        $response = ResourceExport::forQuery(User::query(), BatchedUserResource::class)
            ->chunk(2)
            ->withoutAuthorization()
            ->paginatedJsonOrStreamedExport(Request::create('/export', 'GET', ['format' => 'ndjson']));

        self::assertInstanceOf(StreamedResponse::class, $response);
        self::assertCount(5, $this->dataLines("header\n" . $this->streamToString($response)));
        self::assertSame([2, 2, 1], array_map(count(...), BatchedUserResource::batches()));
    }

    /**
     * It fires the audit hook with the pinned payload once the stream finishes.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testAuditHookFiresWithThePinnedPayload(): void
    {
        $this->seedUsers(3);

        $captured = null;

        $response = ResourceExport::forQuery(User::query(), UserResource::class)
            ->withoutAuthorization()
            ->auditUsing(static function (array $payload) use (&$captured): void {
                $captured = $payload;
            })
            ->paginatedJsonOrStreamedExport($this->exportRequest());

        self::assertInstanceOf(StreamedResponse::class, $response);

        // The audit fires from the stream's completion callback, so drain it.
        $this->streamToString($response);

        self::assertIsArray($captured);
        self::assertSame(3, $captured['row_count']);
        self::assertSame('csv', $captured['format']);
        self::assertArrayHasKey('actor_id', $captured);
        self::assertArrayHasKey('filename', $captured);
    }

    /**
     * It returns 406 when the export resource declares no tabular schema.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testExportWithoutATabularSchemaYields406(): void
    {
        $this->seedUsers(2);

        $this->expectException(NoTabularRepresentation::class);

        ResourceExport::forQuery(User::query(), PlainUserResource::class)
            ->unlimited()
            ->withoutAuthorization()
            ->paginatedJsonOrStreamedExport($this->exportRequest());
    }

    /**
     * It streams explicit hierarchical export requests over the full dataset.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testHierarchicalExportRequestStreamsTheFullDataset(): void
    {
        Event::fake([ExportCompleted::class]);

        $this->seedUsers(25);

        $query = User::query();
        $query->orderBy('id');

        $response = ResourceExport::forQuery($query, PlainUserResource::class)
            ->perPage(10)
            ->chunk(10)
            ->withoutAuthorization()
            ->paginatedJsonOrStreamedExport($this->ndjsonRequest());

        self::assertInstanceOf(StreamedResponse::class, $response);

        $lines = array_values(array_filter(explode("\n", $this->streamToString($response)), static fn (string $line): bool => $line !== ''));

        self::assertCount(25, $lines);
        self::assertSame(['id' => 1, 'name' => 'User 1'], json_decode($lines[0], true));

        Event::assertDispatched(ExportCompleted::class, static fn (ExportCompleted $event): bool => $event->rowCount === 25
            && $event->filename                                                                                      === null
            && $event->format                                                                                        === 'ndjson');
    }

    /**
     * It paginates by the built-in default page size of fifteen.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testPerPageDefaultsToFifteen(): void
    {
        $this->seedUsers(20);

        $response = ResourceExport::forQuery(User::query(), UserResource::class)
            ->paginatedJsonOrStreamedExport($this->jsonRequest());

        $payload = json_decode((string) $response->getContent(), true);

        self::assertIsArray($payload);
        self::assertIsArray($payload['data']);
        self::assertCount(15, $payload['data']);
        self::assertSame(15, $payload['meta']['per_page']);
    }

    /**
     * It reads the configured page size, casting a numeric string to an int.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testPerPageReadsTheConfiguredNumericString(): void
    {
        $this->seedUsers(20);

        Config::set('exporter.negotiation.per_page', '9');

        $response = ResourceExport::forQuery(User::query(), UserResource::class)
            ->paginatedJsonOrStreamedExport($this->jsonRequest());

        $payload = json_decode((string) $response->getContent(), true);

        self::assertIsArray($payload);
        self::assertIsArray($payload['data']);
        self::assertCount(9, $payload['data']);
        self::assertSame(9, $payload['meta']['per_page']);
    }

    /**
     * It streams when the row count exactly equals the configured cap.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testRowCapAllowsExactlyTheMaximum(): void
    {
        $this->seedUsers(5);

        $response = ResourceExport::forQuery(User::query(), UserResource::class)
            ->maxRows(5)
            ->withoutAuthorization()
            ->paginatedJsonOrStreamedExport($this->exportRequest());

        self::assertInstanceOf(StreamedResponse::class, $response);
        self::assertCount(5, $this->dataLines($this->streamToString($response)));
    }

    /**
     * It refuses to stream the full set without an explicit authorization
     * decision - neither authorizeUsing() nor withoutAuthorization().
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testStreamingWithoutAnAuthorizationDecisionThrows(): void
    {
        $this->seedUsers(3);

        $this->expectException(\LogicException::class);

        ResourceExport::forQuery(User::query(), UserResource::class)
            ->paginatedJsonOrStreamedExport($this->exportRequest());
    }

    /**
     * It streams once the caller consciously opts out with
     * withoutAuthorization().
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testWithoutAuthorizationPermitsStreaming(): void
    {
        $this->seedUsers(3);

        $response = ResourceExport::forQuery(User::query(), UserResource::class)
            ->withoutAuthorization()
            ->paginatedJsonOrStreamedExport($this->exportRequest());

        self::assertInstanceOf(StreamedResponse::class, $response);
        self::assertCount(3, $this->dataLines($this->streamToString($response)));
    }

    /**
     * It streams once a passing authorizeUsing() check is registered, and the
     * check actually runs against the full-set query.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testAuthorizeUsingPermitsStreaming(): void
    {
        $this->seedUsers(3);

        $checked = false;

        $response = ResourceExport::forQuery(User::query(), UserResource::class)
            ->authorizeUsing(static function (Request $request, Builder $query) use (&$checked): void {
                $checked = true;
            })
            ->paginatedJsonOrStreamedExport($this->exportRequest());

        self::assertInstanceOf(StreamedResponse::class, $response);

        $lines = $this->dataLines($this->streamToString($response));

        self::assertTrue($checked, 'The registered full-set authorization check must run.');
        self::assertCount(3, $lines);
    }

    /**
     * It rejects a forbidden actor: a throwing authorizeUsing() check stops the
     * export before any byte is streamed.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testAuthorizeUsingRejectsAForbiddenActor(): void
    {
        $this->seedUsers(3);

        $this->expectException(AuthorizationException::class);

        ResourceExport::forQuery(User::query(), UserResource::class)
            ->authorizeUsing(static function (Request $request, Builder $query): void {
                throw new AuthorizationException('Full-set export denied.');
            })
            ->paginatedJsonOrStreamedExport($this->exportRequest());
    }

    /**
     * It rejects a forbidden actor when authorizeUsing() returns false.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testAuthorizeUsingRejectsFalse(): void
    {
        $this->seedUsers(3);

        $this->expectException(AuthorizationException::class);

        ResourceExport::forQuery(User::query(), UserResource::class)
            ->authorizeUsing(static fn (Request $request, Builder $query): bool => false)
            ->paginatedJsonOrStreamedExport($this->exportRequest());
    }

    /**
     * It dispatches the pinned ExportCompleted event with an integer actor id.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testStreamedExportDispatchesExportCompletedWithIntegerActor(): void
    {
        Event::fake([ExportCompleted::class]);

        $this->seedUsers(3);

        $response = ResourceExport::forQuery(User::query(), UserResource::class)
            ->withoutAuthorization()
            ->paginatedJsonOrStreamedExport($this->exportRequestAs(42));

        self::assertInstanceOf(StreamedResponse::class, $response);

        $this->streamToString($response);

        Event::assertDispatched(ExportCompleted::class, static fn (ExportCompleted $event): bool => $event->actorId === 42
            && $event->rowCount                                                                                     === 3
            && $event->format                                                                                       === 'csv'
            && $event->filename                                                                                     === 'users'
            && $event->queued                                                                                       === false);
    }

    /**
     * It resolves a string actor identifier into the audit payload.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testStreamedExportResolvesAStringActorIdentifier(): void
    {
        Event::fake([ExportCompleted::class]);

        $this->seedUsers(2);

        $response = ResourceExport::forQuery(User::query(), UserResource::class)
            ->withoutAuthorization()
            ->paginatedJsonOrStreamedExport($this->exportRequestAs('user-7'));

        self::assertInstanceOf(StreamedResponse::class, $response);

        $this->streamToString($response);

        Event::assertDispatched(ExportCompleted::class, static fn (ExportCompleted $event): bool => $event->actorId === 'user-7');
    }

    /**
     * It records a null actor id when the request carries no user.
     *
     * @return void
     *
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public function testStreamedExportRecordsNullActorWithoutAUser(): void
    {
        Event::fake([ExportCompleted::class]);

        $this->seedUsers(2);

        $response = ResourceExport::forQuery(User::query(), UserResource::class)
            ->withoutAuthorization()
            ->paginatedJsonOrStreamedExport($this->exportRequest());

        self::assertInstanceOf(StreamedResponse::class, $response);

        $this->streamToString($response);

        Event::assertDispatched(ExportCompleted::class, static fn (ExportCompleted $event): bool => $event->actorId === null);
    }

    /**
     * Build a JSON-preferring request.
     *
     * @return \Illuminate\Http\Request
     */
    private function jsonRequest(): Request
    {
        return Request::create('/users', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);
    }

    /**
     * Build a CSV-preferring export request.
     *
     * @return \Illuminate\Http\Request
     */
    private function exportRequest(): Request
    {
        return Request::create('/users', 'GET', server: ['HTTP_ACCEPT' => 'text/csv']);
    }

    /**
     * Build an NDJSON-preferring export request.
     *
     * @return \Illuminate\Http\Request
     */
    private function ndjsonRequest(): Request
    {
        return Request::create('/users', 'GET', server: ['HTTP_ACCEPT' => 'application/x-ndjson']);
    }

    /**
     * Build a CSV-preferring export request authenticated as the given actor.
     *
     * @param  int|string  $id
     * @return \Illuminate\Http\Request
     */
    private function exportRequestAs(int|string $id): Request
    {
        $request = $this->exportRequest();

        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => $id]));

        return $request;
    }

    /**
     * Split a CSV body into its data lines, dropping the heading and trailer.
     *
     * @param  string  $csv
     * @return list<string>
     */
    private function dataLines(string $csv): array
    {
        $lines = array_values(array_filter(explode("\n", $csv), static fn (string $line): bool => $line !== ''));

        array_shift($lines);

        return $lines;
    }
}

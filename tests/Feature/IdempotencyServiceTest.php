<?php

namespace Tests\Feature;

use App\Exceptions\IdempotencyKeyConflictException;
use App\Models\IdempotencyRecord;
use App\Services\Idempotency\IdempotencyService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class IdempotencyServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_same_key_and_payload_replays_the_original_response_once(): void
    {
        $service = app(IdempotencyService::class);
        $operationCalls = 0;
        $operation = function () use (&$operationCalls) {
            $operationCalls++;

            return response()->json(['result' => 'created'], 201);
        };

        $first = $service->execute(
            'same-key',
            'public',
            'POST:/api/v1/test',
            ['name' => 'one'],
            $operation
        );
        $replay = $service->execute(
            'same-key',
            'public',
            'POST:/api/v1/test',
            ['name' => 'one'],
            $operation
        );

        $this->assertSame(1, $operationCalls);
        $this->assertSame(201, $replay->getStatusCode());
        $this->assertSame($first->getData(true), $replay->getData(true));
    }

    public function test_same_key_with_different_payload_throws_idempotency_conflict(): void
    {
        $service = app(IdempotencyService::class);
        $operationCalls = 0;
        $operation = function () use (&$operationCalls) {
            $operationCalls++;

            return response()->json(['result' => 'created'], 201);
        };

        $service->execute(
            'same-key',
            'public',
            'POST:/api/v1/test',
            ['name' => 'one'],
            $operation
        );

        try {
            $service->execute(
                'same-key',
                'public',
                'POST:/api/v1/test',
                ['name' => 'two'],
                $operation
            );
            $this->fail('Expected an idempotency conflict.');
        } catch (IdempotencyKeyConflictException) {
            $this->assertSame(1, $operationCalls);
        }
    }

    public function test_different_keys_execute_the_operation_independently(): void
    {
        $service = app(IdempotencyService::class);
        $operationCalls = 0;
        $operation = function () use (&$operationCalls) {
            $operationCalls++;

            return response()->json(['call' => $operationCalls], 201);
        };

        $service->execute('key-one', 'public', 'POST:/api/v1/test', [], $operation);
        $service->execute('key-two', 'public', 'POST:/api/v1/test', [], $operation);

        $this->assertSame(2, $operationCalls);
    }

    public function test_sqlite_unique_violation_replays_the_existing_record(): void
    {
        $service = app(IdempotencyService::class);
        $operationCalls = 0;
        $operation = function () use (&$operationCalls) {
            $operationCalls++;

            return response()->json(['original' => 'response'], 201);
        };

        $service->execute(
            'sqlite-key',
            'public',
            'POST:/api/v1/test',
            ['value' => 1],
            $operation
        );
        $replay = $service->execute(
            'sqlite-key',
            'public',
            'POST:/api/v1/test',
            ['value' => 1],
            $operation
        );

        $this->assertSame(1, $operationCalls);
        $this->assertSame(['original' => 'response'], $replay->getData(true));
        $this->assertSame(201, $replay->getStatusCode());
    }

    public function test_mysql_competing_insert_result_replays_after_winner_commits(): void
    {
        $record = $this->storeCompletedRecord('mysql-key', ['value' => 1]);
        $mysqlDuplicate = $this->queryException(
            'mysql',
            1062,
            "Duplicate entry 'public-POST-key' for key 'idempotency_records_scope_endpoint_key_unique'"
        );
        $this->throwWhenIdempotencyRecordIsCreated($mysqlDuplicate);

        $operationCalls = 0;
        $response = app(IdempotencyService::class)->execute(
            'mysql-key',
            'public',
            'POST:/api/v1/test',
            ['value' => 1],
            function () use (&$operationCalls) {
                $operationCalls++;

                return response()->json(['should' => 'not run']);
            }
        );

        $this->assertSame(0, $operationCalls);
        $this->assertSame($record->response_body, $response->getData(true));
        $this->assertSame($record->response_status, $response->getStatusCode());
    }

    public function test_other_mysql_unique_constraint_is_not_treated_as_idempotency_conflict(): void
    {
        $exception = $this->queryException(
            'mysql',
            1062,
            "Duplicate entry 'email' for key 'users_email_unique'"
        );
        $this->throwWhenIdempotencyRecordIsCreated($exception);

        try {
            app(IdempotencyService::class)->execute(
                'other-unique',
                'public',
                'POST:/api/v1/test',
                [],
                fn () => response()->json(['unexpected' => true])
            );
            $this->fail('Expected the original database exception.');
        } catch (QueryException $caught) {
            $this->assertSame($exception, $caught);
        }
    }

    public function test_other_sqlite_unique_constraint_is_not_treated_as_idempotency_conflict(): void
    {
        $exception = $this->queryException(
            'sqlite',
            19,
            'UNIQUE constraint failed: idempotency_records.id'
        );
        $this->throwWhenIdempotencyRecordIsCreated($exception);

        try {
            app(IdempotencyService::class)->execute(
                'other-sqlite-unique',
                'public',
                'POST:/api/v1/test',
                [],
                fn () => response()->json(['unexpected' => true])
            );
            $this->fail('Expected the original database exception.');
        } catch (QueryException $caught) {
            $this->assertSame($exception, $caught);
        }
    }

    public function test_sql_error_from_operation_is_not_treated_as_idempotency_conflict(): void
    {
        try {
            app(IdempotencyService::class)->execute(
                'sql-error',
                'public',
                'POST:/api/v1/test',
                [],
                function () {
                    DB::statement('SELECT * FROM table_that_does_not_exist');

                    return response()->json(['unexpected' => true]);
                }
            );
            $this->fail('Expected the original SQL exception.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString(
                'table_that_does_not_exist',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseMissing('idempotency_records', [
            'idempotency_key' => 'sql-error',
        ]);
    }

    public function test_failed_operation_rolls_back_the_reservation(): void
    {
        $service = app(IdempotencyService::class);

        try {
            $service->execute(
                'retry-after-failure',
                'public',
                'POST:/api/v1/test',
                [],
                fn () => throw new RuntimeException('operation failed')
            );
            $this->fail('Expected the operation failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('operation failed', $exception->getMessage());
        }

        $this->assertDatabaseMissing('idempotency_records', [
            'idempotency_key' => 'retry-after-failure',
        ]);
    }

    public function test_preflight_runs_before_both_first_execution_and_replay(): void
    {
        $service = app(IdempotencyService::class);
        $preflightCalls = 0;
        $preflight = function () use (&$preflightCalls): void {
            $preflightCalls++;
        };
        $operation = fn () => response()->json(['created' => true], 201);

        $service->execute(
            'preflight-key',
            'actor',
            'POST:/api/v1/test',
            [],
            $operation,
            $preflight
        );
        $service->execute(
            'preflight-key',
            'actor',
            'POST:/api/v1/test',
            [],
            $operation,
            $preflight
        );

        $this->assertSame(2, $preflightCalls);
    }

    public function test_unsuccessful_response_is_not_saved_as_an_idempotent_result(): void
    {
        $service = app(IdempotencyService::class);

        $response = $service->execute(
            'transient-conflict',
            'actor',
            'POST:/api/v1/test',
            [],
            fn () => response()->json(['error' => 'conflict'], 409)
        );

        $this->assertSame(409, $response->getStatusCode());
        $this->assertDatabaseMissing('idempotency_records', [
            'idempotency_key' => 'transient-conflict',
        ]);
    }

    private function storeCompletedRecord(
        string $key,
        array $payload
    ): IdempotencyRecord {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        return IdempotencyRecord::query()->create([
            'idempotency_key' => $key,
            'actor_scope' => 'public',
            'endpoint' => 'POST:/api/v1/test',
            'payload_hash' => hash_hmac(
                'sha256',
                $json,
                (string) config('app.key')
            ),
            'response_status' => 201,
            'response_body' => ['original' => 'response'],
        ]);
    }

    private function throwWhenIdempotencyRecordIsCreated(
        QueryException $exception
    ): void {
        Event::listen(
            'eloquent.creating: '.IdempotencyRecord::class,
            static function () use ($exception): never {
                throw $exception;
            }
        );
    }

    private function queryException(
        string $driver,
        int $nativeCode,
        string $driverMessage
    ): QueryException {
        $previous = new PDOException(
            "SQLSTATE[23000]: Integrity constraint violation: {$nativeCode} {$driverMessage}"
        );
        $previous->errorInfo = ['23000', $nativeCode, $driverMessage];

        return new QueryException(
            $driver,
            'insert into idempotency_records values (...)',
            [],
            $previous,
            ['driver' => $driver]
        );
    }
}

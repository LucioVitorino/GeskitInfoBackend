<?php

namespace App\Services\Idempotency;

use App\Exceptions\IdempotencyKeyConflictException;
use App\Models\IdempotencyRecord;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class IdempotencyService
{
    public function execute(
        string $key,
        string $actorScope,
        string $endpoint,
        array $payload,
        Closure $operation,
        ?Closure $preflight = null
    ): JsonResponse {
        $payloadHash = $this->generatePayloadHash($payload);

        return DB::transaction(function () use (
            $key,
            $actorScope,
            $endpoint,
            $payloadHash,
            $operation,
            $preflight
        ) {
            if ($preflight !== null) {
                $preflight();
            }

            try {
                // Reservar a chave para esta operação.
                $record = IdempotencyRecord::create([
                    'idempotency_key' => $key,
                    'actor_scope' => $actorScope,
                    'endpoint' => $endpoint,
                    'payload_hash' => $payloadHash,
                ]);
            } catch (QueryException $exception) {
                if (! $this->isIdempotencyKeyUniqueViolation($exception)) {
                    throw $exception;
                }

                return $this->replayExistingResponse(
                    $key,
                    $actorScope,
                    $endpoint,
                    $payloadHash,
                    $exception
                );
            }

            // Executar a operação principal.
            $response = $operation();

            if (! $response instanceof JsonResponse) {
                throw new RuntimeException(
                    'A operação deve devolver uma resposta JSON.'
                );
            }

            if (! $response->isSuccessful()) {
                $record->delete();

                return $response;
            }

            // Guardar o resultado original.
            $record->response_status = $response->getStatusCode();
            $record->response_body = $response->getData(true);
            $record->save();

            return $response;
        });
    }

    private function isIdempotencyKeyUniqueViolation(
        QueryException $exception
    ): bool {
        $driver = $exception->getConnectionDetails()['driver'] ?? null;
        $errorInfo = $exception->errorInfo
            ?? $exception->getPrevious()?->errorInfo
            ?? [];
        $nativeCode = $errorInfo[1] ?? null;
        $message = $exception->getMessage();

        if ($driver === 'mysql') {
            return $nativeCode === 1062
                && str_contains(
                    $message,
                    'idempotency_records_scope_endpoint_key_unique'
                );
        }

        if ($driver !== 'sqlite' || ! in_array($nativeCode, [19, 2067], true)) {
            return false;
        }

        if (! preg_match(
            '/unique constraint failed:\s*([^\r\n(]+)/i',
            $message,
            $matches
        )) {
            return false;
        }

        $columns = array_map(
            static fn (string $column): string => strtolower(trim(
                $column,
                " `\"[]\t\n\r\0\x0B"
            )),
            explode(',', $matches[1])
        );

        return $columns === [
            'idempotency_records.actor_scope',
            'idempotency_records.endpoint',
            'idempotency_records.idempotency_key',
        ];
    }

    private function replayExistingResponse(
        string $key,
        string $actorScope,
        string $endpoint,
        string $payloadHash,
        QueryException $originalException
    ): JsonResponse {
        $record = IdempotencyRecord::query()
            ->where('idempotency_key', $key)
            ->where('actor_scope', $actorScope)
            ->where('endpoint', $endpoint)
            ->first();

        if (! $record) {
            throw $originalException;
        }

        // A mesma chave não pode representar dados diferentes.
        if (! hash_equals($record->payload_hash, $payloadHash)) {
            throw new IdempotencyKeyConflictException;
        }

        if (
            $record->response_status === null ||
            $record->response_body === null
        ) {
            throw new RuntimeException(
                'A operação anterior não possui uma resposta concluída.'
            );
        }

        // Reproduzir a resposta original.
        return response()->json(
            $record->response_body,
            $record->response_status
        );
    }

    private function generatePayloadHash(array $payload): string
    {
        $normalizedPayload = $this->normalizePayload($payload);

        $json = json_encode(
            $normalizedPayload,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_THROW_ON_ERROR
        );

        return hash_hmac(
            'sha256',
            $json,
            (string) config('app.key')
        );
    }

    private function normalizePayload(array $payload): array
    {
        // Ordenar as chaves dos objectos associativos.
        if (! array_is_list($payload)) {
            ksort($payload);
        }

        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = $this->normalizePayload($value);
            }
        }

        return $payload;
    }
}

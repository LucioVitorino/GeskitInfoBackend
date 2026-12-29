<?php

namespace Tests\Feature;

use App\Exceptions\EmailAlreadyRegisteredException;
use App\Exceptions\IdempotencyKeyConflictException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class ApiResponseEnvelopeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/api/v1/__test/errors/{kind}', function (string $kind) {
            match ($kind) {
                'validation' => throw ValidationException::withMessages([
                    'email' => ['O e-mail é inválido.'],
                ]),
                'authentication' => throw new AuthenticationException(),
                'authorization' => throw new AuthorizationException(),
                'model-not-found' => throw (new ModelNotFoundException())
                    ->setModel('App\\Models\\User'),
                'route-not-found' => throw new NotFoundHttpException(),
                'email-conflict' => throw new EmailAlreadyRegisteredException(),
                'idempotency-conflict' => throw new IdempotencyKeyConflictException(),
                'business-conflict' => throw new ConflictHttpException(
                    'conflict-internal-secret-marker'
                ),
                'internal' => throw new \RuntimeException('internal-secret-marker'),
                default => abort(404),
            };
        });
    }

    public function test_success_response_uses_the_common_envelope_and_request_id_header(): void
    {
        $response = $this->getJson('/api/v1/test');

        $response->assertOk();

        $body = $response->json();
        $this->assertSame(['success', 'message', 'data', 'errors'], array_keys($body));
        $this->assertTrue($body['success']);
        $this->assertNull($body['errors']);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f-]{36}$/i',
            $response->headers->get('X-Request-ID')
        );
    }

    public function test_api_errors_use_the_common_envelope_and_preserve_status_codes(): void
    {
        $cases = [
            'validation' => [422, 'VALIDATION_ERROR'],
            'authentication' => [401, 'UNAUTHENTICATED'],
            'authorization' => [403, 'FORBIDDEN'],
            'model-not-found' => [404, 'RESOURCE_NOT_FOUND'],
            'route-not-found' => [404, 'ROUTE_NOT_FOUND'],
            'email-conflict' => [409, 'EMAIL_ALREADY_REGISTERED'],
            'idempotency-conflict' => [409, 'IDEMPOTENCY_KEY_REUSED'],
            'business-conflict' => [409, 'BUSINESS_CONFLICT'],
            'internal' => [500, 'INTERNAL_SERVER_ERROR'],
        ];

        foreach ($cases as $kind => [$status, $code]) {
            $response = $this->getJson("/api/v1/__test/errors/{$kind}");

            $response->assertStatus($status);
            $body = $response->json();

            $this->assertSame(
                ['success', 'message', 'data', 'errors'],
                array_keys($body),
                "Unexpected envelope for {$kind} error."
            );
            $this->assertFalse($body['success']);
            $this->assertNull($body['data']);
            $this->assertSame($code, $body['errors']['code']);
            $this->assertMatchesRegularExpression(
                '/^[0-9a-f-]{36}$/i',
                $response->headers->get('X-Request-ID')
            );
        }
    }

    public function test_validation_details_remain_structured_inside_errors(): void
    {
        $response = $this->getJson('/api/v1/__test/errors/validation');

        $response->assertUnprocessable()
            ->assertJsonPath('errors.code', 'VALIDATION_ERROR')
            ->assertJsonPath(
                'errors.details.email.0',
                'O e-mail é inválido.'
            );
    }

    public function test_internal_error_does_not_expose_exception_details(): void
    {
        $response = $this->getJson('/api/v1/__test/errors/internal');

        $response->assertInternalServerError();
        $this->assertStringNotContainsString(
            'internal-secret-marker',
            $response->getContent()
        );
        $this->assertStringNotContainsString(
            'RuntimeException',
            $response->getContent()
        );
    }

    public function test_business_conflict_uses_a_safe_message_and_null_details(): void
    {
        $response = $this->getJson('/api/v1/__test/errors/business-conflict');

        $response->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data', null)
            ->assertJsonPath('errors.code', 'BUSINESS_CONFLICT')
            ->assertJsonPath('errors.details', null);

        $this->assertStringNotContainsString(
            'conflict-internal-secret-marker',
            $response->getContent()
        );
        $this->assertNotEmpty($response->headers->get('X-Request-ID'));
    }
}

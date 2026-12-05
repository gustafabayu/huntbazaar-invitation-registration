<?php

namespace Tests\Feature;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class ErrorHandlingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_test/errors/server', function (): never {
            throw new RuntimeException('DO_NOT_EXPOSE_THIS_MESSAGE');
        });

        Route::get('/_test/errors/not-found', function (): never {
            abort(404);
        });

        Route::get('/_test/errors/validation', function (): never {
            throw ValidationException::withMessages(['email' => 'Invalid email.']);
        });

        Route::get('/_test/errors/auth', function (): never {
            throw new AuthenticationException;
        });

        Route::get('/_test/errors/response', function (): never {
            throw new HttpResponseException(response('Custom response', 418));
        });
    }

    public function test_request_id_is_server_generated_and_returned_in_response_header(): void
    {
        Log::spy();

        $response = $this->withHeader('X-Request-ID', 'client-controlled-value')->get('/');
        $requestId = $response->headers->get('X-Request-ID');

        $this->assertNotSame('client-controlled-value', $requestId);
        $this->assertTrue(Str::isUuid($requestId));

        Log::shouldHaveReceived('withContext')
            ->once()
            ->with(['request_id' => $requestId]);
        Log::shouldHaveReceived('withoutContext')
            ->twice();
    }

    public function test_unexpected_json_errors_are_generic_and_logged_with_safe_context(): void
    {
        config(['app.debug' => true]);
        Log::spy();

        $response = $this->getJson('/_test/errors/server');
        $requestId = $response->json('request_id');

        $response->assertStatus(500)
            ->assertJson([
                'message' => 'An unexpected error occurred.',
                'request_id' => $requestId,
            ])
            ->assertDontSee('DO_NOT_EXPOSE_THIS_MESSAGE')
            ->assertDontSee(RuntimeException::class)
            ->assertHeader('X-Request-ID', $requestId);

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function (string $message, array $context) use ($requestId): bool {
                return $message === 'Unhandled application exception'
                    && array_keys($context) === ['exception_class', 'exception_file', 'exception_line', 'request_id']
                    && $context['request_id'] === $requestId
                    && $context['exception_class'] === RuntimeException::class
                    && $context['exception_file'] === 'ErrorHandlingTest.php'
                    && $context['exception_line'] > 0;
            });
    }

    public function test_unexpected_html_errors_are_generic_and_include_reference_id(): void
    {
        $response = $this->get('/_test/errors/server');
        $requestId = $response->headers->get('X-Request-ID');

        $response->assertStatus(500)
            ->assertSee('An unexpected error occurred.')
            ->assertSee($requestId)
            ->assertDontSee('DO_NOT_EXPOSE_THIS_MESSAGE');
    }

    public function test_client_errors_keep_their_framework_status(): void
    {
        $response = $this->getJson('/_test/errors/not-found');

        $response->assertNotFound()
            ->assertHeader('X-Request-ID');

        $this->assertTrue(Str::isUuid($response->headers->get('X-Request-ID')));
    }

    public function test_validation_authentication_and_explicit_responses_keep_their_status(): void
    {
        $this->getJson('/_test/errors/validation')
            ->assertUnprocessable();

        $this->getJson('/_test/errors/auth')
            ->assertUnauthorized();

        $this->getJson('/_test/errors/response')
            ->assertStatus(418)
            ->assertSee('Custom response');
    }
}

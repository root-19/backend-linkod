<?php

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * A list of exception types with their corresponding custom log levels.
     *
     * @var array<class-string<\Throwable>, \Psr\Log\LogLevel::*>
     */
    protected $levels = [
        //
    ];

    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<\Throwable>>
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        // Every api/* request gets a JSON error in the { success, message, errors? }
        // shape the mobile app expects, regardless of its Accept header.
        $this->renderable(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return $this->renderApiException($e);
        });
    }

    /**
     * Convert an exception into the API's JSON error shape.
     */
    protected function renderApiException(Throwable $e): JsonResponse
    {
        if ($e instanceof AuthenticationException) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        if ($e instanceof ValidationException) {
            return response()->json([
                'success' => false,
                'message' => $e->validator->errors()->first() ?: $e->getMessage(),
                'errors' => $e->errors(),
            ], $e->status);
        }

        // ModelNotFoundException / AuthorizationException are already converted to
        // HttpExceptions by prepareException() before renderable callbacks run.
        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $message = match ($status) {
                401 => 'Unauthenticated.',
                403 => 'This action is unauthorized.',
                404 => 'Not found.',
                405 => 'Method not allowed.',
                413 => 'Payload too large.',
                419 => 'Session expired.',
                429 => 'Too many requests. Please slow down and try again shortly.',
                503 => 'Service unavailable. Please try again later.',
                default => $e->getMessage() ?: (Response::$statusTexts[$status] ?? 'Error'),
            };

            return response()->json(['success' => false, 'message' => $message], $status, $e->getHeaders());
        }

        $debug = (bool) config('app.debug');

        return response()->json(array_filter([
            'success' => false,
            'message' => $debug ? ($e->getMessage() ?: get_class($e)) : 'Server error. Please try again later.',
            'exception' => $debug ? get_class($e) : null,
        ], fn ($v) => $v !== null), 500);
    }
}

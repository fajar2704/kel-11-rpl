<?php

use App\Domain\Support\DomainError;
use App\Http\Middleware\EnforceSession;
use App\Http\Middleware\RequireRole;
use App\Http\Middleware\SecureHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(SecureHeaders::class);
        $middleware->web(append: [EnforceSession::class]);
        $middleware->alias(['role' => RequireRole::class]);
        // Isi `*` hanya bila aplikasi selalu berada di belakang proxy tepercaya.
        $middleware->trustProxies(at: env('TRUSTED_PROXIES') ?: null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([DomainError::class]);
        $exceptions->dontFlash(['password', 'current_password', 'nik', 'phone', 'identifier']);

        // Amplop kesalahan API: kode stabil, pesan, kesalahan per kolom, dan ID permintaan.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return $e instanceof DomainError ? response()->view('errors.403', ['message' => $e->getMessage()], $e->status) : null;
            }
            [$status, $code, $message, $extra] = match (true) {
                $e instanceof DomainError => [$e->status, $e->errorCode, $e->getMessage(), $e->extra],
                $e instanceof ValidationException => [422, 'VALIDATION_FAILED', 'Periksa kembali isian yang ditandai.', ['errors' => $e->errors()]],
                $e instanceof HttpExceptionInterface => match ($e->getStatusCode()) {
                    404 => [404, 'NOT_FOUND', 'Data tidak ditemukan.', []],
                    419 => [419, 'SESSION_EXPIRED', 'Sesi berakhir. Muat ulang halaman untuk melanjutkan.', []],
                    429 => [429, 'TOO_MANY_REQUESTS', 'Terlalu banyak permintaan. Tunggu sebentar lalu coba lagi.', []],
                    default => [$e->getStatusCode(), 'REQUEST_FAILED', 'Permintaan tidak dapat diproses.', []],
                },
                default => [500, 'SERVER_ERROR', 'Terjadi gangguan pada sistem. Coba lagi beberapa saat.', []],
            };

            return response()->json(['code' => $code, 'message' => $message, 'request_id' => $request->attributes->get('request_id')] + $extra, $status);
        });
    })->create();

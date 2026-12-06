<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trimStrings(except: ['new_password', 'new_password_confirmation']);
        $middleware->trustProxies(at: '*');
        $middleware->trustHosts(at: ['^localhost$', '^127\.0\.0\.1$', '^.+\.ngrok-free\.dev$', '^.+\.trycloudflare\.com$']);
        // Bỏ qua CSRF cho tất cả API routes (React dùng Bearer Token, không cần CSRF)
        $middleware->validateCsrfTokens(except: [
            'api/*',
        ]);

        // Thêm CORS middleware vào toàn bộ API
        $middleware->api(append: [
            \App\Http\Middleware\CorsMiddleware::class,
            \App\Http\Middleware\RateLimitMiddleware::class,
        ]);

        // Thêm CORS vào web group để xử lý preflight OPTIONS từ React
        $middleware->web(append: [
            \App\Http\Middleware\CorsMiddleware::class,
        ]);

        // Alias cho middleware
        $middleware->alias([
            'admin' => \App\Http\Middleware\AdminMiddleware::class,
            'locked' => \App\Http\Middleware\EnsureAccountNotLocked::class,
            'cors' => \App\Http\Middleware\CorsMiddleware::class,
            'rate-limit' => \App\Http\Middleware\RateLimitMiddleware::class,
            'stock.permission' => \App\Http\Middleware\StockPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();

<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions) {
    $exceptions->render(function (AuthenticationException $e, Request $request) {
        if ($request->is('api/*')) {
            return response()->json([
                'status'  => false,
                'message' => 'សូមចូលប្រើប្រាស់ (Login) ជាមុនសិន ឬ Token របស់អ្នកមិនត្រឹមត្រូវ។',
            ], 401);
        }
    });

    $exceptions->render(function (NotFoundHttpException $e, Request $request) {
        if ($request->is('api/*')) {
            return response()->json([
                'status'  => false,
                'message' => 'រកមិនឃើញ API Endpoint ដែលអ្នកបានស្នើសុំទេ។',
            ], 404);
        }
    });

    $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) {
        if ($request->is('api/*')) {
            return response()->json([
                'status'  => false,
                'message' => 'វិធីសាស្ត្រ HTTP Method មិនត្រូវបានអនុញ្ញាតសម្រាប់ Endpoint នេះទេ។',
            ], 405);
        }
    });
})->create();

<?php

use App\Http\Controllers\McpTokenController;
use App\Http\Middleware\McpActivityLogMiddleware;
use App\Http\Middleware\McpTransportMiddleware;
use App\Mcp\Servers\EngineServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\ValidateOrigin;

// Streamable HTTP transport. laravel/mcp registers POST for the JSON-RPC
// endpoint and answers GET/DELETE with 405, as the spec requires.
Mcp::web('/mcp', EngineServer::class)
    ->middleware([McpTransportMiddleware::class, McpActivityLogMiddleware::class]);

// Every other method answers the same 405, `Allow: POST`, in JSON, instead of laravel/mcp's empty GET and DELETE
// answers and the framework's HTML page.
Route::match(['GET', 'HEAD', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], '/mcp', static fn (): JsonResponse => new JsonResponse(
    ['message' => 'The MCP endpoint takes JSON-RPC over POST only.'],
    405,
    ['Allow' => 'POST'],
))->middleware(ValidateOrigin::class);

Route::get('/mcp/check', [McpTokenController::class, 'check']);

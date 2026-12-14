<?php

use App\Http\Controllers\MCP\OAuthRegisterController;
use App\Http\Middleware\McpEnabled;
use App\Mcp\Servers\OpenGrcServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

/*
|--------------------------------------------------------------------------
| AI Routes (MCP Servers)
|--------------------------------------------------------------------------
|
| This file defines the MCP (Model Context Protocol) server endpoints.
| These routes allow AI clients to interact with OpenGRC via HTTP.
|
| OAuth Endpoints:
|   - /.well-known/oauth-protected-resource/{path?} - Resource metadata
|   - /.well-known/oauth-authorization-server/{path?} - OAuth server config
|   - /oauth/register - Dynamic client registration
|   - /oauth/authorize - Authorization endpoint (via Passport)
|   - /oauth/token - Token endpoint (via Passport)
|
| MCP Endpoint:
|   - POST /mcp/opengrc - MCP server (requires OAuth token with mcp:use scope)
|
*/

// OAuth 2.1 discovery and registration endpoints
// These are public routes for OAuth discovery, but MCP must be enabled.
// 'api' is named here, not only in RouteServiceProvider: laravel/mcp also loads
// this file without middleware and skips re-registering the bare
// .well-known routes, so without it they would lose the api rate limit.
Route::middleware(['api', McpEnabled::class])->group(function () {
    // laravel/mcp serves the discovery documents (including
    // token_endpoint_auth_methods_supported: none for public clients). It only
    // advertises registration_endpoint when a route named mcp.oauth.register
    // exists, so our own registration controller must carry that name.
    Mcp::oauthRoutes('oauth', registration: false);

    // Passport-compatible dynamic client registration
    Route::post('oauth/register', OAuthRegisterController::class)
        ->name('mcp.oauth.register');
});

// HTTP MCP endpoint - requires OAuth token via Passport
// Enable/disable via Settings > AI Settings > MCP Server
Route::middleware([McpEnabled::class])->group(function () {
    Mcp::web('/mcp/opengrc', OpenGrcServer::class)
        ->middleware(['auth:api', 'throttle:mcp']);
});

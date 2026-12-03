<?php

declare(strict_types=1);

namespace Hn\McpServer\Middleware;

use Hn\McpServer\Http\CorsHeadersTrait;
use Hn\McpServer\Http\FileUploadEndpoint;
use Hn\McpServer\Http\RequestUrlTrait;
use Hn\McpServer\Http\McpEndpoint;
use Hn\McpServer\Http\OAuthAuthorizeEndpoint;
use Hn\McpServer\Http\OAuthTokenEndpoint;
use Hn\McpServer\Http\OAuthMetadataEndpoint;
use Hn\McpServer\Http\OAuthRegisterEndpoint;
use Hn\McpServer\Http\OAuthResourceMetadataEndpoint;
use Hn\McpServer\Http\OAuthAuthServerMetadataEndpoint;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Routing\SiteMatcher;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Unified PSR-15 Middleware to handle all MCP Server routes
 * Provides clean URLs for MCP protocol, OAuth flow, and discovery endpoints
 */
class McpServerMiddleware implements MiddlewareInterface
{
    use RequestUrlTrait;

    private Context $context;

    public function __construct(Context $context)
    {
        $this->context = $context;
    }
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();

        // Strip the site path prefix so routing works in subdirectory installations
        $sitePath = $this->getRequestSitePath($request);
        if ($sitePath !== '') {
            if ($path === $sitePath) {
                $path = '/';
            } elseif (str_starts_with($path, $sitePath . '/')) {
                $path = substr($path, strlen($sitePath));
            }
        }

        // Both endpoints below run MCP tools, and those reach into core APIs that
        // still read $GLOBALS['TYPO3_REQUEST']: DataHandler's RTE transformation,
        // for instance, validates href values through DefaultSanitizerBuilder,
        // whose closure throws a RuntimeException (1775675289) without an active
        // request. This middleware answers the routes itself, so the core
        // RequestHandler that usually publishes the request never runs for them.
        // Tools act as an authenticated backend user, and a frontend-typed request
        // without site, language and TypoScript breaks Extbase and Locales.
        // This middleware runs before the backend site resolver, which always
        // attaches a site, and listeners rely on that (EXT:secure_downloads calls
        // getRootPageId() on it while generating public file URLs). Resolve it the
        // same way: these requests are bound to no page, which yields the NullSite.
        if ($path === '/mcp' || $path === '/mcp_upload') {
            $request = $request->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
            if ($request->getAttribute('site') === null) {
                $request = $request->withAttribute('site', GeneralUtility::makeInstance(SiteMatcher::class)->matchByPageId(0));
            }
            $GLOBALS['TYPO3_REQUEST'] = $request;
        }

        // Route to appropriate endpoint
        return match($path) {
            // Main MCP endpoint
            '/mcp' => GeneralUtility::makeInstance(McpEndpoint::class)($request),

            // Pre-signed file upload target (UploadFile tool)
            '/mcp_upload' => GeneralUtility::makeInstance(FileUploadEndpoint::class)($request),

            // OAuth endpoints
            '/mcp_oauth/authorize' => GeneralUtility::makeInstance(OAuthAuthorizeEndpoint::class)($request),
            '/mcp_oauth/token' => GeneralUtility::makeInstance(OAuthTokenEndpoint::class)($request),
            '/mcp_oauth/metadata' => GeneralUtility::makeInstance(OAuthMetadataEndpoint::class)($request),
            '/mcp_oauth/register' => GeneralUtility::makeInstance(OAuthRegisterEndpoint::class)($request),
            '/mcp_oauth/resource' => GeneralUtility::makeInstance(OAuthResourceMetadataEndpoint::class)($request),
            
            // OAuth discovery endpoints (.well-known)
            '/.well-known/oauth-authorization-server' => GeneralUtility::makeInstance(OAuthAuthServerMetadataEndpoint::class)($request),
            '/.well-known/oauth-protected-resource' => GeneralUtility::makeInstance(OAuthResourceMetadataEndpoint::class)($request),
            '/.well-known/oauth-protected-resource/mcp' => GeneralUtility::makeInstance(OAuthResourceMetadataEndpoint::class)($request),

            // TYPO3 main page with OAuth continuation check
            '/typo3/main' => $this->handleOAuthCookieContinuation($request, $handler),
            
            // All other routes
            default => $handler->handle($request),
        };
    }
    
    /**
     * Handle OAuth cookie continuation after login
     */
    private function handleOAuthCookieContinuation(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $cookies = $request->getCookieParams();
        
        // Check if OAuth cookie exists
        if (!isset($cookies['tx_mcpserver_oauth'])) {
            return $handler->handle($request); // No OAuth cookie, handle normally
        }
        
        $cookieValue = $cookies['tx_mcpserver_oauth'];
        
        // Decode and validate OAuth data
        $oauthData = json_decode(base64_decode($cookieValue), true);
        if (!is_array($oauthData)) {
            return $handler->handle($request); // Invalid data, continue normal flow
        }
        
        // Check if user is now authenticated using Context API
        $backendUserAspect = $this->context->getAspect('backend.user');
        if (!$backendUserAspect->isLoggedIn()) {
            return $handler->handle($request); // User still not authenticated, continue normal flow
        }
        
        // User is authenticated, redirect back to OAuth authorization endpoint
        $queryParams = http_build_query([
            'client_id' => $oauthData['client_id'] ?? '',
            'client_name' => $oauthData['client_name'] ?? '',
            'redirect_uri' => $oauthData['redirect_uri'] ?? '',
            'code_challenge' => $oauthData['code_challenge'] ?? '',
            'code_challenge_method' => $oauthData['code_challenge_method'] ?? '',
            'state' => $oauthData['state'] ?? ''
        ]);
        
        $oauthAuthorizeUrl = $this->getRequestSitePath($request) . '/mcp_oauth/authorize?' . $queryParams;
        
        $stream = new Stream('php://temp', 'rw');
        $stream->write('');
        $stream->rewind();
        
        return new Response(
            $stream,
            302,
            ['Location' => $oauthAuthorizeUrl]
        );
    }
}
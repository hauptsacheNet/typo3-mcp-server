<?php

declare(strict_types=1);

namespace Hn\McpServer\Service;

use Hn\McpServer\Http\RequestUrlTrait;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Service for centralizing site and domain information
 */
class SiteInformationService
{
    use RequestUrlTrait;

    protected SiteFinder $siteFinder;
    protected ?ServerRequestInterface $currentRequest = null;

    public function __construct()
    {
        $this->siteFinder = GeneralUtility::makeInstance(SiteFinder::class);
    }

    /**
     * Set the current HTTP request for context
     */
    public function setCurrentRequest(?ServerRequestInterface $request): void
    {
        $this->currentRequest = $request;
    }

    /**
     * Turn a possibly-relative URL into an absolute one.
     *
     * Order of preference: scheme/host of the active HTTP request, then the
     * first configured site whose base carries a host, then TYPO3's
     * TYPO3_REQUEST_HOST environment value. Returns the input unchanged when
     * none of those resolve a host (e.g. CLI/stdio without a configured site)
     * — better an honest relative URL than an invented one.
     *
     * @param string|null $url Anything from a relative path ("fileadmin/x.jpg")
     *                         to a leading-slash path ("/x.jpg") to an already
     *                         absolute URL.
     */
    public function makeAbsoluteUrl(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return $url;
        }
        // Already absolute (http://, https://, data:, etc.)
        if (preg_match('#^[a-z][a-z0-9+\-.]*://#i', $url) || str_starts_with($url, '//')) {
            return $url;
        }

        $base = $this->resolveRequestOrSiteBase();
        if ($base === null) {
            return $url;
        }

        return $base . '/' . ltrim($url, '/');
    }

    /**
     * Returns "<scheme>://<host>" from the active request, or the first site
     * whose base has a host, or TYPO3_REQUEST_HOST as a last resort.
     */
    protected function resolveRequestOrSiteBase(): ?string
    {
        if ($this->currentRequest !== null) {
            // Same resolution as the HTTP endpoints: NormalizedParams-based,
            // which keeps non-standard ports, reverse proxy configuration and
            // subdirectory installations intact.
            $base = $this->getRequestBaseUrl($this->currentRequest);
            if (parse_url($base, PHP_URL_HOST) !== null) {
                return $base;
            }
        }

        try {
            foreach ($this->siteFinder->getAllSites() as $site) {
                $siteBase = $site->getBase();
                if ($siteBase->getHost() !== '') {
                    $scheme = $siteBase->getScheme() ?: 'https';
                    $port = $siteBase->getPort();
                    return $scheme . '://' . $siteBase->getHost() . ($port ? ':' . $port : '');
                }
            }
        } catch (\Throwable) {
            // Ignore and fall through to the env-based fallback
        }

        $envHost = GeneralUtility::getIndpEnv('TYPO3_REQUEST_HOST');
        if (is_string($envHost) && $envHost !== '') {
            // TYPO3_REQUEST_HOST is "<scheme>://<host>" — accept only when the host
            // segment is actually populated, otherwise we'd build URLs like
            // "http:///fileadmin/x.jpg" in CLI/test contexts without a server name.
            $parts = parse_url($envHost);
            if (!empty($parts['host'])) {
                return $envHost;
            }
        }
        return null;
    }

    /**
     * The hosts the sites of this instance are reachable under, as GetPage resolves
     * URLs against them: the base of every site and of each of its languages.
     *
     * Both are already resolved for the current application context, so a matching
     * baseVariant has replaced the configured base, and variants meant for other
     * contexts (a staging host on production) are left out: GetPage would refuse
     * their URLs. A language may carry a host of its own, as on sites that serve
     * one domain per country.
     *
     * @return list<string>
     */
    public function getAllDomains(): array
    {
        $domains = [];

        foreach ($this->siteFinder->getAllSites() as $site) {
            $bases = [$site->getBase()];
            foreach ($site->getAllLanguages() as $siteLanguage) {
                $bases[] = $siteLanguage->getBase();
            }
            foreach ($bases as $base) {
                // A base like "/" or "/en/" has no host of its own
                if ($base->getHost() !== '') {
                    $domains[] = $base->getHost();
                }
            }
        }

        // Hosts the URLs handed out point at, where listeners moved them off the site
        // base (e.g. the frontendBase of a decoupled frontend)
        try {
            foreach (GeneralUtility::makeInstance(RecordUrlService::class)->getPublicHosts() as $publicHost) {
                $domains[] = $publicHost;
            }
        } catch (\Throwable) {
            // Domain hints are optional
        }

        // If no domains found but we have a current request, try to use the host header
        if (empty($domains) && $this->currentRequest !== null) {
            $host = $this->currentRequest->getHeaderLine('Host');
            if (!empty($host)) {
                $domains[] = $host;
            }
        }

        return array_values(array_unique($domains));
    }

    /**
     * Get formatted text listing all available domains for tool descriptions
     * 
     * @return string Formatted text describing available domains
     */
    public function getAvailableDomainsText(): string
    {
        $domains = $this->getAllDomains();
        
        if (empty($domains)) {
            return 'No specific domains configured. Use page IDs or relative paths.';
        }
        
        if (count($domains) === 1) {
            return 'Available domain: ' . $domains[0];
        }
        
        return 'Available domains: ' . implode(', ', $domains);
    }
}

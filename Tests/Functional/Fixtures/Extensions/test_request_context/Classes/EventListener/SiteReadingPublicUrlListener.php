<?php

declare(strict_types=1);

namespace Hn\TestRequestContext\EventListener;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\ApplicationType;
use TYPO3\CMS\Core\Resource\Event\GeneratePublicUrlForResourceEvent;

/**
 * Reads the site of a backend request without a null check while a public
 * file URL is generated, like EXT:secure_downloads does for protected files:
 * the core backend SiteResolver guarantees a site attribute (NullSite at least).
 * Every upload test that builds a public URL for its response covers it.
 */
final class SiteReadingPublicUrlListener
{
    public function __invoke(GeneratePublicUrlForResourceEvent $event): void
    {
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if ($request instanceof ServerRequestInterface && ApplicationType::fromRequest($request)->isBackend()) {
            $request->getAttribute('site')->getRootPageId();
        }
    }
}

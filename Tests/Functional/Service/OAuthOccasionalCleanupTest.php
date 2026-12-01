<?php

declare(strict_types=1);

namespace Hn\McpServer\Tests\Functional\Service;

use Hn\McpServer\Http\OAuthTokenEndpoint;
use Hn\McpServer\Service\OAuthService;
use Hn\McpServer\Tests\Functional\AbstractFunctionalTest;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Expired codes, expired tokens and stale clients are cleaned up while the
 * server is being used - no scheduler task to set up on every installation.
 */
class OAuthOccasionalCleanupTest extends AbstractFunctionalTest
{
    private OAuthService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = GeneralUtility::makeInstance(OAuthService::class);
    }

    #[Test]
    public function issuingATokenCleansUpExpiredCodes(): void
    {
        $this->insertExpiredCode();

        $response = $this->exchangeACode();

        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $this->assertSame(0, $this->countExpiredCodes());
    }

    #[Test]
    public function cleanupRunsAtMostOncePerHour(): void
    {
        $this->service->cleanupExpiredOccasionally();
        $this->insertExpiredCode();

        $this->service->cleanupExpiredOccasionally();

        $this->assertSame(1, $this->countExpiredCodes());
    }

    #[Test]
    public function cleanupRunsAgainAfterAnHour(): void
    {
        $this->service->cleanupExpiredOccasionally();
        $this->insertExpiredCode();
        GeneralUtility::makeInstance(Registry::class)->set('tx_mcpserver', 'oauthCleanupLastRun', time() - 3601);

        $this->service->cleanupExpiredOccasionally();

        $this->assertSame(0, $this->countExpiredCodes());
    }

    private function exchangeACode(): \Psr\Http\Message\ResponseInterface
    {
        $client = $this->service->registerClient(['client_name' => 'Cleanup', 'redirect_uris' => ['https://example.com/cb']]);
        $code = $this->service->createAuthorizationCode(1, 'Cleanup', '', '', 'S256', $client['client_id']);
        $request = (new ServerRequest('https://example.com/mcp_oauth/token', 'POST'))
            ->withParsedBody(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $client['client_id']]);
        return (new OAuthTokenEndpoint())($request);
    }

    private function insertExpiredCode(): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_mcpserver_oauth_codes')
            ->insert('tx_mcpserver_oauth_codes', [
                'pid' => 0,
                'tstamp' => time() - 7200,
                'crdate' => time() - 7200,
                'code' => 'expired-' . bin2hex(random_bytes(8)),
                'be_user_uid' => 1,
                'client_name' => 'Cleanup',
                'expires' => time() - 3600,
            ]);
    }

    private function countExpiredCodes(): int
    {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tx_mcpserver_oauth_codes');
        return (int)$queryBuilder->count('uid')
            ->from('tx_mcpserver_oauth_codes')
            ->where($queryBuilder->expr()->lt('expires', $queryBuilder->createNamedParameter(time())))
            ->executeQuery()
            ->fetchOne();
    }
}

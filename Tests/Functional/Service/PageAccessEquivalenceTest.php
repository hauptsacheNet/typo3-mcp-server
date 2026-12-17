<?php

declare(strict_types=1);

namespace Hn\McpServer\Tests\Functional\Service;

use Hn\McpServer\Service\PageAccessService;
use Hn\McpServer\Tests\Functional\Traits\RestrictedEditorTrait;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Queries that are already limited to one page check the page permission in PHP
 * instead of repeating the list of all readable pages in the SQL. Both ways have
 * to give the same answer for every kind of row, or the shortcut would become a
 * hole: the SQL restriction is the reference here.
 */
class PageAccessEquivalenceTest extends FunctionalTestCase
{
    use RestrictedEditorTrait;

    protected array $coreExtensionsToLoad = [
        'workspaces',
        'frontend',
    ];

    protected array $testExtensionsToLoad = [
        'mcp_server',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/be_users.csv');
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/pages.csv');
        $this->importRestrictedEditorFixture();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/restricted_editor_subpages.csv');

        $pages = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('pages');
        $base = ['pid' => 1, 'doktype' => 1, 'perms_userid' => 1, 'perms_groupid' => 10, 'perms_user' => 31, 'perms_group' => 31];
        // Translations of a readable and of an unreadable page
        $pages->insert('pages', $base + ['uid' => 40, 'title' => 'Translation of 20', 'sys_language_uid' => 1, 'l10n_parent' => 20]);
        $pages->insert('pages', $base + ['uid' => 41, 'title' => 'Translation of 21', 'sys_language_uid' => 1, 'l10n_parent' => 21]);
        // Workspace versions and a move pointer of a readable and of an unreadable page
        $pages->insert('pages', $base + ['uid' => 42, 'title' => 'Version of 20', 't3ver_oid' => 20, 't3ver_wsid' => 10]);
        $pages->insert('pages', $base + ['uid' => 43, 'title' => 'Version of 21', 't3ver_oid' => 21, 't3ver_wsid' => 10]);
        $pages->insert('pages', $base + ['uid' => 44, 'title' => 'Move pointer of 23', 't3ver_oid' => 23, 't3ver_wsid' => 10, 't3ver_state' => 4]);
        // A readable page below a page that does not grant "show"
        $pages->insert('pages', ['uid' => 45, 'pid' => 22, 'title' => 'Below secret', 'doktype' => 1, 'perms_userid' => 1, 'perms_groupid' => 10, 'perms_user' => 31, 'perms_group' => 31]);

        $this->actAsBackendUser(self::RESTRICTED_EDITOR_UID);
    }

    public function testPageRowCheckMatchesTheSqlRestrictionForEveryPageRow(): void
    {
        $access = GeneralUtility::makeInstance(PageAccessService::class);

        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $queryBuilder->select('*')->from('pages')->orderBy('uid');
        $rows = $queryBuilder->executeQuery()->fetchAllAssociative();
        $this->assertGreaterThan(8, count($rows));

        $sqlQueryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
        $sqlQueryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $sqlQueryBuilder->select('uid')->from('pages')->where($access->buildRecordRestriction($sqlQueryBuilder, 'pages'))->orderBy('uid');
        $viaSql = array_map('intval', $sqlQueryBuilder->executeQuery()->fetchFirstColumn());

        $viaPhp = array_values(array_map(
            static fn(array $row): int => (int)$row['uid'],
            array_filter($rows, static fn(array $row): bool => $access->isPageRowReadable($row))
        ));

        $this->assertContains(20, $viaSql);
        $this->assertContains(40, $viaSql);
        $this->assertNotContains(41, $viaSql);
        $this->assertSame($viaSql, $viaPhp);
    }

    public function testPageIdCheckMatchesTheSqlRestrictionForRecordsOfEveryPage(): void
    {
        $access = GeneralUtility::makeInstance(PageAccessService::class);
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tt_content');

        foreach ([1, 20, 21, 22, 23, 40, 41, 42, 45, 9999] as $pid) {
            $connection->insert('tt_content', ['uid' => 900 + $pid, 'pid' => $pid, 'header' => 'Probe', 'CType' => 'html']);

            $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tt_content');
            $queryBuilder->getRestrictions()->removeAll();
            $queryBuilder->count('uid')->from('tt_content')->where(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter(900 + $pid, \Doctrine\DBAL\ParameterType::INTEGER)),
                $access->buildRecordRestriction($queryBuilder, 'tt_content')
            );
            $viaSql = (int)$queryBuilder->executeQuery()->fetchOne() === 1;

            $this->assertSame($viaSql, $access->isReadablePageId($pid), 'pid ' . $pid);
        }
        $this->assertTrue($access->isReadablePageId(20));
        $this->assertFalse($access->isReadablePageId(21));
    }

    public function testPageListIsLeftOutOfTheSqlOnlyForRecordsOnAReadablePage(): void
    {
        $access = GeneralUtility::makeInstance(PageAccessService::class);
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tt_content');

        $this->assertNull($access->buildRecordRestrictionOnPage($queryBuilder, 'tt_content', 20));
        $this->assertSame($access->buildRecordRestriction($queryBuilder, 'tt_content'), $access->buildRecordRestrictionOnPage($queryBuilder, 'tt_content', 21));
        $this->assertSame($access->buildRecordRestriction($queryBuilder, 'tt_content'), $access->buildRecordRestrictionOnPage($queryBuilder, 'tt_content', 0));
        $this->assertSame($access->buildRecordRestriction($queryBuilder, 'pages'), $access->buildRecordRestrictionOnPage($queryBuilder, 'pages', 20));
    }
}

<?php

declare(strict_types=1);

namespace Hn\McpServer\Tests\Functional\MCP\Tool;

use Hn\McpServer\MCP\Tool\GetPageTreeTool;
use Hn\McpServer\Service\LanguageService;
use Hn\McpServer\Service\SiteInformationService;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Hn\McpServer\Tests\Functional\Traits\RestrictedEditorTrait;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * A tree request is bounded: depth is capped and the number of listed pages
 * has a budget, so one call cannot walk a whole site.
 */
class GetPageTreeLimitTest extends FunctionalTestCase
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
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/be_users.csv');
        $this->setUpBackendUser(1);
    }

    public function testDepthIsCappedAndDeeperPagesAreCounted(): void
    {
        // A chain of 14 pages: 101 at the top, 114 at the bottom
        for ($uid = 101; $uid <= 114; $uid++) {
            $this->insertPage($uid, $uid === 101 ? 0 : $uid - 1);
        }

        $text = $this->createTool()->execute(['startPage' => 0, 'depth' => 99])->content[0]->text;

        $this->assertStringContainsString('[110] Page 110 [Page] (1 subpages)', $text);
        $this->assertStringNotContainsString('[111]', $text);
        $this->assertStringContainsString('depth is capped at 10 levels', $text);
    }

    public function testBudgetEndingInsideALevelMarksTheLeftOutSiblings(): void
    {
        $this->insertPage(101, 0);
        for ($uid = 102; $uid <= 109; $uid++) {
            $this->insertPage($uid, 101);
        }

        $result = $this->createSmallBudgetTool()->execute(['startPage' => 0, 'depth' => 3]);

        $this->assertFalse($result->isError, json_encode($result->jsonSerialize()));
        $text = $result->content[0]->text;
        $this->assertSame(6, preg_match_all('/^\s*- \[/m', $text));
        $this->assertStringContainsString('[106]', $text);
        $this->assertStringNotContainsString('[107]', $text);
        $this->assertStringContainsString('  - … 3 more pages not listed (use ReadTable on "pages" with pid 101', $text);
        $this->assertStringContainsString('[TREE TRUNCATED', $text);
    }

    public function testLargeFirstBranchDoesNotStarveTheNextOne(): void
    {
        $this->insertPage(101, 0);
        for ($uid = 102; $uid <= 107; $uid++) {
            $this->insertPage($uid, 101);
        }
        $this->insertPage(201, 0);
        $this->insertPage(202, 201);

        $text = $this->createSmallBudgetTool()->execute(['startPage' => 0, 'depth' => 3])->content[0]->text;

        $this->assertStringContainsString('[202]', $text);
        // What the small branch leaves over goes to the large one
        $this->assertStringContainsString('[104]', $text);
        $this->assertStringContainsString('3 more pages not listed (use ReadTable on "pages" with pid 101', $text);
    }

    public function testBudgetLeftByASmallBranchGoesToALargeOneBeforeAnythingIsCut(): void
    {
        // 6 pages in total: exactly the budget, whatever the order of the roots
        $this->insertPage(101, 0);
        for ($uid = 102; $uid <= 105; $uid++) {
            $this->insertPage($uid, 101);
        }
        $this->insertPage(201, 0);

        $text = $this->createSmallBudgetTool()->execute(['startPage' => 0, 'depth' => 3])->content[0]->text;

        $this->assertStringContainsString('[105]', $text);
        $this->assertStringNotContainsString('TRUNCATED', $text);
        $this->assertStringNotContainsString('more pages not listed', $text);
    }

    public function testRootViewOfARestrictedEditorPointsToReadTableWithoutPid(): void
    {
        $this->importRestrictedEditorFixture();
        $mounts = [];
        for ($uid = 101; $uid <= 108; $uid++) {
            $this->insertPage($uid, 1, perms: 1);
            $mounts[] = $uid;
        }
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('be_groups')
            ->update('be_groups', ['db_mountpoints' => implode(',', $mounts)], ['uid' => 10]);
        $this->actAsBackendUser(self::RESTRICTED_EDITOR_UID);

        $text = $this->createSmallBudgetTool()->execute(['startPage' => 0, 'depth' => 1])->content[0]->text;

        $this->assertStringContainsString('- … 2 more pages not listed (use ReadTable on "pages" without a pid filter to list them)', $text);
        $this->assertStringNotContainsString('with pid 0', $text);
    }

    public function testBudgetEndingOnTheTopLevelMarksTheLeftOutPages(): void
    {
        for ($uid = 101; $uid <= 108; $uid++) {
            $this->insertPage($uid, 0);
        }

        $text = $this->createSmallBudgetTool()->execute(['startPage' => 0, 'depth' => 1])->content[0]->text;

        $this->assertStringContainsString('[106]', $text);
        $this->assertStringNotContainsString('[107]', $text);
        $this->assertStringContainsString('- … 2 more pages not listed (use ReadTable on "pages" with pid 0', $text);
    }

    public function testTreeWithinBudgetIsNotMarkedTruncated(): void
    {
        $this->insertPage(101, 0);
        $this->insertPage(102, 101);

        $text = $this->createTool()->execute(['startPage' => 0, 'depth' => 3])->content[0]->text;

        $this->assertStringNotContainsString('TRUNCATED', $text);
        $this->assertStringContainsString('[102]', $text);
    }

    private function createTool(): GetPageTreeTool
    {
        return new GetPageTreeTool(
            GeneralUtility::makeInstance(SiteInformationService::class),
            GeneralUtility::makeInstance(LanguageService::class)
        );
    }

    private function createSmallBudgetTool(): GetPageTreeTool
    {
        return new class (GeneralUtility::makeInstance(SiteInformationService::class), GeneralUtility::makeInstance(LanguageService::class)) extends GetPageTreeTool {
            protected const MAX_PAGES = 6;
        };
    }

    private function insertPage(int $uid, int $pid, int $perms = 0): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('pages')->insert('pages', [
            'uid' => $uid,
            'pid' => $pid,
            'title' => 'Page ' . $uid,
            'sorting' => $uid,
            'doktype' => 1,
            'sys_language_uid' => 0,
            'perms_everybody' => $perms,
        ]);
    }
}

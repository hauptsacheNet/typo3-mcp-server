<?php

declare(strict_types=1);

namespace Hn\McpServer\Tests\Functional\NewsExtension;

use Hn\McpServer\MCP\Tool\Record\WriteTableTool;
use Hn\McpServer\Tests\Functional\AbstractFunctionalTest;
use Mcp\Types\CallToolResult;

/**
 * Record folders close every page column with mod.SHARED.colPos_list = -1: the
 * folder holds news records (or products, references, ...), and the page module
 * must not offer content there. The content elements of such a record still
 * live on the folder page, in the record's inline field
 * (tt_content.tx_news_related_news here). They sit in no page column, so the
 * column restriction of the page module does not apply to them, just as
 * FormEngine does not check it when they are added in the record's form.
 *
 * Nothing here is specific to news: every inline relation with a foreign_field
 * to tt_content is recognized from TCA.
 */
class NewsContentElementsColPosListTest extends AbstractFunctionalTest
{
    private const CLOSED_FOLDER_TSCONFIG = "mod.SHARED.colPos_list = -1\nmod.web_layout.hideRestrictedCols = 1\n";

    protected array $testExtensionsToLoad = [
        'news',
        'mcp_server',
    ];

    private int $newsUid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->getConnectionForTable('pages')->update('pages', ['TSconfig' => self::CLOSED_FOLDER_TSCONFIG], ['uid' => 1]);

        $result = $this->write('tx_news_domain_model_news', 'create', null, ['title' => 'News in a closed folder']);
        $this->assertFalse($result->isError, json_encode($result->jsonSerialize()));
        $this->newsUid = (int)json_decode($result->content[0]->text, true)['uid'];
    }

    public function testContentElementOfARecordIsCreatedInTheClosedFolder(): void
    {
        $result = $this->write('tt_content', 'create', null, [
            'CType' => 'text',
            'header' => 'Element of the news',
            'colPos' => 0,
            'tx_news_related_news' => $this->newsUid,
        ]);

        $this->assertFalse($result->isError, json_encode($result->jsonSerialize()));
    }

    public function testContentElementOfARecordIsCreatedWithoutColPos(): void
    {
        $result = $this->write('tt_content', 'create', null, [
            'CType' => 'text',
            'header' => 'Element of the news',
            'tx_news_related_news' => $this->newsUid,
        ]);

        $this->assertFalse($result->isError, json_encode($result->jsonSerialize()));
    }

    public function testContentElementOfARecordMovesToAnotherClosedFolder(): void
    {
        $this->getConnectionForTable('pages')->update('pages', ['TSconfig' => self::CLOSED_FOLDER_TSCONFIG], ['uid' => 2]);
        $uid = $this->createNewsElement();

        $result = $this->write('tt_content', 'update', $uid, ['pid' => 2]);

        $this->assertFalse($result->isError, json_encode($result->jsonSerialize()));
    }

    /**
     * A content element of no record is placed in a page column, and the folder
     * has none open. The error names the way that works.
     */
    public function testStandaloneContentElementInTheClosedFolderIsRefused(): void
    {
        $result = $this->write('tt_content', 'create', null, [
            'CType' => 'text',
            'header' => 'Standalone',
            'colPos' => 0,
        ]);

        $this->assertTrue($result->isError, json_encode($result->jsonSerialize()));
        $text = $result->content[0]->text;
        $this->assertStringContainsString('No column of this page is open for new content.', $text);
        $this->assertStringContainsString('set the field that links it to that record', $text);
    }

    /**
     * Detached from its record, the element would be page content of the folder.
     */
    public function testContentElementDetachedFromItsRecordIsRefused(): void
    {
        $uid = $this->createNewsElement();

        $result = $this->write('tt_content', 'update', $uid, ['tx_news_related_news' => 0, 'pid' => 1]);

        $this->assertTrue($result->isError, json_encode($result->jsonSerialize()));
        $this->assertStringContainsString('mod.SHARED.colPos_list', $result->content[0]->text);
    }

    private function createNewsElement(): int
    {
        $result = $this->write('tt_content', 'create', null, [
            'CType' => 'text',
            'header' => 'Element of the news',
            'tx_news_related_news' => $this->newsUid,
        ]);
        $this->assertFalse($result->isError, json_encode($result->jsonSerialize()));
        return (int)json_decode($result->content[0]->text, true)['uid'];
    }

    private function write(string $table, string $action, ?int $uid, array $data): CallToolResult
    {
        $params = ['table' => $table, 'action' => $action, 'data' => $data];
        if ($uid !== null) {
            $params['uid'] = $uid;
        } else {
            $params['pid'] = 1;
        }
        return (new WriteTableTool())->execute($params);
    }
}

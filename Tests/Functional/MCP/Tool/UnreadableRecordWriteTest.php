<?php

declare(strict_types=1);

namespace Hn\McpServer\Tests\Functional\MCP\Tool;

use Hn\McpServer\MCP\Tool\Record\WriteTableTool;
use Hn\McpServer\Tests\Functional\Traits\RestrictedEditorTrait;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * An update or translation of a record the editor may not read is refused like
 * one of a record that does not exist, before any of its stored values are used
 * in the validation (record type, display conditions of required fields, ...).
 */
class UnreadableRecordWriteTest extends FunctionalTestCase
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
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importRestrictedEditorFixture();
        $this->actAsBackendUser(self::RESTRICTED_EDITOR_UID);
    }

    public function testUpdateOfUnreadableRecordIsRefusedLikeAMissingOne(): void
    {
        $unreadable = $this->update(self::UNMOUNTED_HTML_ELEMENT_UID);
        $missing = $this->update(9999);

        $this->assertTrue($unreadable->isError, json_encode($unreadable->jsonSerialize()));
        $this->assertTrue($missing->isError, json_encode($missing->jsonSerialize()));
        $this->assertSame(
            'Validation error: Record ' . self::UNMOUNTED_HTML_ELEMENT_UID . " not found in table 'tt_content'",
            $unreadable->content[0]->text
        );
        $this->assertSame("Validation error: Record 9999 not found in table 'tt_content'", $missing->content[0]->text);
        $this->assertSame('HTML block elsewhere', $this->fetchRawRecord('tt_content', self::UNMOUNTED_HTML_ELEMENT_UID)['header']);
    }

    public function testTranslationOfUnreadableRecordIsRefusedLikeAMissingOne(): void
    {
        $unreadable = $this->translate(self::UNMOUNTED_HTML_ELEMENT_UID);
        $missing = $this->translate(9999);

        $this->assertTrue($unreadable->isError, json_encode($unreadable->jsonSerialize()));
        $this->assertSame($missing->content[0]->text, $unreadable->content[0]->text);
    }

    public function testUpdateOfReadableRecordStillWorks(): void
    {
        $result = $this->update(self::HTML_ELEMENT_UID);

        $this->assertFalse($result->isError, json_encode($result->jsonSerialize()));
    }

    private function update(int $uid): \Mcp\Types\CallToolResult
    {
        return (new WriteTableTool())->execute([
            'action' => 'update',
            'table' => 'tt_content',
            'uid' => $uid,
            'data' => ['header' => 'Changed'],
        ]);
    }

    private function translate(int $uid): \Mcp\Types\CallToolResult
    {
        return (new WriteTableTool())->execute([
            'action' => 'translate',
            'table' => 'tt_content',
            'uid' => $uid,
            'data' => ['sys_language_uid' => 1, 'header' => 'Übersetzt'],
        ]);
    }
}

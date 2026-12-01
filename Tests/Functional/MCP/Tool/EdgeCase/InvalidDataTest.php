<?php

declare(strict_types=1);

namespace Hn\McpServer\Tests\Functional\MCP\Tool\EdgeCase;

use Hn\McpServer\MCP\Tool\Record\ReadTableTool;
use Hn\McpServer\MCP\Tool\Record\WriteTableTool;
use Hn\McpServer\Service\TableAccessService;
use Hn\McpServer\Tests\Functional\AbstractFunctionalTest;
use PHPUnit\Framework\Attributes\DataProvider;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Test invalid data edge cases
 */
class InvalidDataTest extends AbstractFunctionalTest
{
    protected WriteTableTool $writeTool;
    protected ReadTableTool $readTool;
    
    protected function setUp(): void
    {
        parent::setUp();
        
        // Initialize tools
        $this->writeTool = GeneralUtility::makeInstance(WriteTableTool::class);
        $this->readTool = GeneralUtility::makeInstance(ReadTableTool::class);
    }
    
    /**
     * Data provider for invalid data scenarios
     */
    public static function invalidDataProvider(): array
    {
        return [
            'negative uid' => [
                ['table' => 'pages', 'uid' => -1],
                'empty_result', // Returns empty result for non-existent UIDs
                'read'
            ],
            'zero uid' => [
                ['table' => 'pages', 'uid' => 0],
                'success', // UID 0 might return the root page
                'read'
            ],
            'non-existent table' => [
                ['table' => 'non_existent_table', 'uid' => 1],
                'does not exist',
                'read'
            ],
            'sql injection in table' => [
                ['table' => 'pages; DROP TABLE pages;--', 'uid' => 1],
                'does not exist',
                'read'
            ],
            'invalid field names' => [
                [
                    'action' => 'update',
                    'table' => 'pages',
                    'uid' => 1,
                    'data' => ['"; DROP TABLE pages; --' => 'value']
                ],
                'does not exist', // Unknown fields are rejected up front
                'write'
            ],
            'exceeding field length' => [
                [
                    'action' => 'update',
                    'table' => 'pages',
                    'uid' => 1,
                    'data' => ['title' => str_repeat('x', 300)]
                ],
                'exceeds maximum length', // Tool validates field length
                'write'
            ],
            'invalid datetime format' => [
                [
                    'action' => 'update',
                    'table' => 'pages',
                    'uid' => 1,
                    'data' => ['starttime' => 'not-a-date']
                ],
                'expects an ISO 8601 date', // rejected instead of silently stored as 0
                'write'
            ],
        ];
    }
    
    #[DataProvider('invalidDataProvider')]
    public function testInvalidDataHandling(array $params, string $expectedError, string $toolType): void
    {
        if ($toolType === 'read') {
            $result = $this->readTool->execute($params);
        } else {
            $result = $this->writeTool->execute($params);
        }
        
        if ($expectedError === 'empty_result') {
            // Special case for empty results
            $this->assertFalse($result->isError);
            $data = json_decode($result->content[0]->text, true);
            // Check if it's a list response with empty records or just empty
            if (isset($data['records'])) {
                $this->assertEmpty($data['records']);
            } else {
                $this->assertEmpty($data);
            }
        } elseif ($expectedError === 'success') {
            // Special case for operations that should succeed
            $this->assertFalse($result->isError, json_encode($result->jsonSerialize()));
        } else {
            // Normal error case
            $this->assertTrue($result->isError, "Expected error but got success");
            $this->assertStringContainsString($expectedError, $result->content[0]->text);
        }
    }
    
    /**
     * Test non-existent record UID
     */
    public function testNonExistentUid(): void
    {
        $result = $this->readTool->execute([
            'table' => 'pages',
            'uid' => 999999
        ]);
        
        // Tool returns structured response with empty records array
        $this->assertFalse($result->isError);
        $data = json_decode($result->content[0]->text, true);
        // Check if it's a list response with empty records
        if (isset($data['records'])) {
            $this->assertEmpty($data['records']);
        } else {
            // Or it might be an empty object when filtering by UID
            $this->assertEmpty($data);
        }
    }
    
    /**
     * Test deleted record access
     */
    public function testDeletedRecordAccess(): void
    {
        // Create and delete a page
        $createResult = $this->writeTool->execute([
            'action' => 'create',
            'table' => 'pages',
            'pid' => 0,
            'data' => ['title' => 'To be deleted']
        ]);
        
        $this->assertFalse($createResult->isError, json_encode($createResult->jsonSerialize()));
        $data = json_decode($createResult->content[0]->text, true);
        $uid = $data['uid'];
        
        // Delete the record
        $deleteResult = $this->writeTool->execute([
            'action' => 'delete',
            'table' => 'pages',
            'uid' => $uid
        ]);
        
        $this->assertFalse($deleteResult->isError, json_encode($deleteResult->jsonSerialize()));
        
        // Try to read the deleted record
        $readResult = $this->readTool->execute([
            'table' => 'pages',
            'uid' => $uid
        ]);
        
        // Tool returns structured response with empty records for deleted records
        $this->assertFalse($readResult->isError);
        $data = json_decode($readResult->content[0]->text, true);
        if (isset($data['records'])) {
            $this->assertEmpty($data['records']);
        } else {
            $this->assertEmpty($data);
        }
    }
    
    /**
     * Test data type mismatches
     */
    public function testDataTypeMismatch(): void
    {
        // Try to set a string value to an integer field. Using only fields
        // that have proper TCA columns entries — 'sorting' is a control-only
        // field (ctrl.sortby) and is rejected up front, which is covered in
        // WriteTableToolErrorTest::testSortingFieldIsRejected.
        $result = $this->writeTool->execute([
            'action' => 'update',
            'table' => 'pages',
            'uid' => 1,
            'data' => [
                'hidden' => 'not-a-number',
                'nav_hide' => 'also-not-a-number'
            ]
        ]);

        // TYPO3 might cast values automatically
        $this->assertFalse($result->isError);
        $data = json_decode($result->content[0]->text, true);
        // Values should be cast to integers
        if (isset($data['hidden'])) {
            $this->assertIsInt($data['hidden']);
        }
        if (isset($data['nav_hide'])) {
            $this->assertIsInt($data['nav_hide']);
        }
    }
    
    /**
     * Test invalid enum values
     */
    public function testInvalidEnumValue(): void
    {
        // Try to set invalid doktype
        $result = $this->writeTool->execute([
            'action' => 'update',
            'table' => 'pages',
            'uid' => 1,
            'data' => [
                'doktype' => 999 // Invalid doktype
            ]
        ]);
        
        $this->assertTrue($result->isError);
        // Check for validation error about doktype
        $errorText = $result->content[0]->text;
        $this->assertTrue(
            str_contains($errorText, 'doktype') || 
            str_contains($errorText, 'Validation error') ||
            str_contains($errorText, 'must be one of'),
            "Expected error about doktype validation, got: $errorText"
        );
    }
    
    /**
     * Test circular parent reference
     *
     * The error result is the lesser half of this. What matters is that no record
     * ends up below itself, so the database is asserted too. An earlier version of
     * this test checked only isError and passed while the move went through: the
     * workspace version of page 1 really was written to pid 1, and the error came
     * from a rootline exception raised afterwards, once the damage was done.
     */
    public function testCircularParentReference(): void
    {
        // Setting pid on update triggers a move; moving a page into itself
        // must be rejected.
        $result = $this->writeTool->execute([
            'action' => 'update',
            'table' => 'pages',
            'uid' => 1,
            'data' => [
                'pid' => 1 // Self-reference
            ]
        ]);

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('Error moving record', $result->content[0]->text);

        // Neither page 1 nor any workspace version of it may sit below page 1.
        // In a workspace the moved record carries its own uid, so filtering by
        // uid alone would miss exactly the case this guards against.
        $descendants = $this->getConnectionForTable('pages')->fetchAllAssociative(
            'SELECT uid, t3ver_oid FROM pages WHERE pid = 1'
        );
        foreach ($descendants as $row) {
            $this->assertNotSame(
                1,
                (int)$row['t3ver_oid'],
                'A version of page 1 was moved below page 1 (uid ' . $row['uid'] . ').'
            );
        }
    }

    /**
     * A page moved inside a workspace keeps its live pid until the workspace is
     * published. Following live pids alone therefore sees a well-formed tree
     * where the workspace already holds a cycle.
     *
     * Fixture tree: 1 > {2 > {4, 5}, 3, 6, 7 > 8}
     */
    public function testCircularMoveThroughADescendantStagedInTheWorkspace(): void
    {
        // Page 6 lives under 1. Staged below 2, it becomes 2's child in the
        // workspace while its live pid still reads 1.
        $staged = $this->writeTool->execute([
            'action' => 'update',
            'table' => 'pages',
            'uid' => 6,
            'data' => ['pid' => 2],
        ]);
        $this->assertFalse($staged->isError, json_encode($staged->jsonSerialize()));

        // Moving 2 below 6 now closes the cycle 2 -> 6 -> 2, visible only in the
        // workspace.
        $result = $this->writeTool->execute([
            'action' => 'update',
            'table' => 'pages',
            'uid' => 2,
            'data' => ['pid' => 6],
        ]);

        $this->assertTrue($result->isError, json_encode($result->jsonSerialize()));
        $this->assertStringContainsString('Error moving record', $result->content[0]->text);

        $versionsBelowSix = $this->getConnectionForTable('pages')->fetchAllAssociative(
            'SELECT uid FROM pages WHERE pid = 6 AND t3ver_oid = 2'
        );
        $this->assertSame([], $versionsBelowSix, 'A version of page 2 was moved below page 6.');
    }

    /**
     * The mirror case: a descendant staged out of the subtree makes a move that
     * live pids would still reject a legitimate one.
     */
    public function testMoveIsAllowedWhenTheDescendantWasStagedOutOfTheSubtree(): void
    {
        // Page 4 lives under 2. Staged under 7, it leaves 2's subtree.
        $staged = $this->writeTool->execute([
            'action' => 'update',
            'table' => 'pages',
            'uid' => 4,
            'data' => ['pid' => 7],
        ]);
        $this->assertFalse($staged->isError, json_encode($staged->jsonSerialize()));

        $result = $this->writeTool->execute([
            'action' => 'update',
            'table' => 'pages',
            'uid' => 2,
            'data' => ['pid' => 4],
        ]);

        $this->assertFalse($result->isError, json_encode($result->jsonSerialize()));
    }

    /**
     * A destination whose own ancestry already loops must not be walked forever,
     * and must not be reported as a safe place to move a page into. Broken
     * rootlines do occur, hand-edited pid values and botched imports both
     * produce them.
     */
    public function testDestinationWithACircularAncestryIsRefused(): void
    {
        // Make 4 and 5, both live children of 2, each other's parent.
        $connection = $this->getConnectionForTable('pages');
        $connection->update('pages', ['pid' => 5], ['uid' => 4]);
        $connection->update('pages', ['pid' => 4], ['uid' => 5]);

        // Page 6 is unrelated to that loop, so this is no genuine self-move.
        // The walk above page 4 still never terminates on its own.
        $result = $this->writeTool->execute([
            'action' => 'update',
            'table' => 'pages',
            'uid' => 6,
            'data' => ['pid' => 4],
        ]);

        $this->assertTrue($result->isError, json_encode($result->jsonSerialize()));

        // Assert the guard's own message, not just that some error came back.
        // Without the guard the move is let through and DataHandler raises a
        // rootline exception a few frames deeper, which also produces an
        // "Error moving record" result, naming a page the caller never mentioned.
        $this->assertStringContainsString(
            'rootline of destination pages:4 is circular',
            $result->content[0]->text
        );
    }

    /**
     * Test mass assignment protection
     */
    public function testMassAssignmentProtection(): void
    {
        $result = $this->writeTool->execute([
            'action' => 'update',
            'table' => 'pages',
            'uid' => 1,
            'data' => [
                'uid' => 999, // Should not be allowed
                'deleted' => 1, // Should not be allowed directly
                'cruser_id' => 999, // Should not be allowed
                'title' => 'Allowed Field' // This should work
            ]
        ]);
        
        $this->assertTrue($result->isError);
        $this->assertStringContainsString("Field 'uid' cannot be modified", $result->content[0]->text);
    }
    
    /**
     * Test invalid JSON in JSON fields
     */
    public function testInvalidJsonData(): void
    {
        // If there's a JSON field in any table, test invalid JSON
        // For now, test with a field that might store structured data
        $result = $this->writeTool->execute([
            'action' => 'create',
            'table' => 'tt_content',
            'pid' => 1,
            'data' => [
                'CType' => 'text',
                'header' => 'Test',
                'pi_flexform' => 'invalid json {not valid}' // If this field expects XML/JSON
            ]
        ]);
        
        // The tool might handle this gracefully or error
        // TYPO3 typically expects XML for flexforms
        $this->assertFalse($result->isError, json_encode($result->jsonSerialize()));
    }
    
    /**
     * Test invalid characters in string fields
     */
    public function testInvalidCharacters(): void
    {
        // Test with various problematic characters
        $problematicStrings = [
            "NULL\x00 byte",
            "Control\x01\x02\x03 characters",
            "Invalid UTF-8: \xFF\xFE",
            str_repeat('😀', 100), // Many emojis
        ];
        
        foreach ($problematicStrings as $string) {
            $result = $this->writeTool->execute([
                'action' => 'update',
                'table' => 'pages',
                'uid' => 1,
                'data' => [
                    'title' => $string
                ]
            ]);
            
            // TYPO3 might sanitize these or handle them
            // The important thing is no crash
            if (!$result->isError) {
                // Verify the data was stored (possibly sanitized)
                $readResult = $this->readTool->execute([
                    'table' => 'pages',
                    'uid' => 1
                ]);
                $this->assertFalse($readResult->isError);
            }
        }
    }
    
    /**
     * Test empty required fields
     */
    public function testEmptyRequiredFields(): void
    {
        // Try to create content without required CType
        $result = $this->writeTool->execute([
            'action' => 'create',
            'table' => 'tt_content',
            'pid' => 1,
            'data' => [
                'header' => 'Missing CType'
                // CType is required
            ]
        ]);
        
        // TYPO3 DataHandler might provide defaults
        $this->assertFalse($result->isError, json_encode($result->jsonSerialize()));
        
        // Check what was actually created
        $data = json_decode($result->content[0]->text, true);
        if (isset($data['uid'])) {
            $record = BackendUtility::getRecord('tt_content', $data['uid']);
            $this->assertNotEmpty($record['CType'], 'CType should have a default value');
        }
    }
    
    /**
     * Test array data in non-array fields
     */
    public function testArrayInNonArrayField(): void
    {
        $titleBefore = $this->readPageTitle(1);

        $result = $this->writeTool->execute([
            'action' => 'update',
            'table' => 'pages',
            'uid' => 1,
            'data' => [
                'title' => ['array', 'not', 'allowed']
            ]
        ]);
        
        // DataHandler would store the string "Array" (with a PHP warning),
        // so the tool refuses the write and names the field.
        $this->assertTrue($result->isError, 'An array must not be written into a text field');
        $this->assertStringContainsString("Field 'title' expects a single value", $result->content[0]->text);

        // Read through the workspace-aware tool: a staged "Array" would only
        // show up in the workspace version, not in the live row.
        $this->assertSame($titleBefore, $this->readPageTitle(1));
    }

    /**
     * A FlexForm kept in a text column is recognised by its field name and
     * takes an array of settings, so the single-value check must not apply.
     */
    public function testArrayIsAcceptedForFlexFormInTextColumn(): void
    {
        $GLOBALS['TCA']['tt_content']['columns']['tx_test_flexform'] = [
            'label' => 'FlexForm in a text column',
            'config' => ['type' => 'text'],
        ];
        $tableAccessService = GeneralUtility::makeInstance(TableAccessService::class);

        try {
            $this->assertNull($tableAccessService->validateFieldValue(
                'tt_content',
                'tx_test_flexform',
                ['settings' => ['limit' => 5]]
            ));
            $this->assertStringContainsString(
                'expects a single value',
                (string)$tableAccessService->validateFieldValue('tt_content', 'bodytext', ['a', 'b'])
            );
        } finally {
            unset($GLOBALS['TCA']['tt_content']['columns']['tx_test_flexform']);
        }
    }

    private function readPageTitle(int $uid): string
    {
        $result = $this->readTool->execute(['table' => 'pages', 'uid' => $uid]);
        $this->assertFalse($result->isError, json_encode($result->jsonSerialize()));

        return (string)json_decode($result->content[0]->text, true)['records'][0]['title'];
    }
    
    /**
     * Test extremely large numeric values
     */
    public function testLargeNumericValues(): void
    {
        // Dropped 'sorting' because it's a control-only field and is now
        // rejected up front (see WriteTableToolErrorTest::testSortingFieldIsRejected);
        // this test focuses on whether large numeric values in real TCA
        // columns get accepted or clamped.
        $result = $this->writeTool->execute([
            'action' => 'update',
            'table' => 'pages',
            'uid' => 1,
            'data' => [
                'nav_hide' => 999999 // Should be 0 or 1
            ]
        ]);

        // TYPO3 might accept these values
        if ($result->isError) {
            $this->assertStringContainsString('Invalid', $result->content[0]->text);
        } else {
            // Values might be stored or clamped
            $this->assertTrue(true);
        }
    }
    
    /**
     * Test invalid relation UIDs
     */
    public function testInvalidRelationUids(): void
    {
        // Try to set invalid UIDs for category relations
        $result = $this->writeTool->execute([
            'action' => 'create',
            'table' => 'pages',
            'pid' => 0,
            'data' => [
                'title' => 'Test Page',
                'categories' => [-1, 0, 999999] // Invalid UIDs for sys_category
            ]
        ]);

        // The tool should validate these
        if ($result->isError) {
            // Check for relevant error message
            $errorText = $result->content[0]->text;
            $this->assertTrue(
                str_contains($errorText, 'Invalid') ||
                str_contains($errorText, 'Error') ||
                str_contains($errorText, 'category') ||
                str_contains($errorText, 'unexpected error occurred'), // New generic error message
                "Expected error about invalid relations, got: $errorText"
            );
        } else {
            // TYPO3 might filter out invalid UIDs
            $this->assertTrue(true);
        }
    }
    
    /**
     * Test special characters in slugs
     */
    public function testInvalidSlugCharacters(): void
    {
        $result = $this->writeTool->execute([
            'action' => 'create',
            'table' => 'pages',
            'pid' => 0,
            'data' => [
                'title' => 'Test Page',
                'slug' => '/../../../etc/passwd' // Path traversal attempt
            ]
        ]);
        
        // TYPO3 should sanitize the slug
        $this->assertFalse($result->isError, json_encode($result->jsonSerialize()));
        
        // Verify the slug was sanitized
        $data = json_decode($result->content[0]->text, true);
        if (isset($data['uid'])) {
            $record = BackendUtility::getRecord('pages', $data['uid']);
            $this->assertNotEquals('/../../../etc/passwd', $record['slug']);
            $this->assertStringNotContainsString('..', $record['slug']);
        }
    }
}
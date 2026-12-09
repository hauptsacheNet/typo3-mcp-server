<?php

declare(strict_types=1);

namespace Hn\McpServer\Tests\Functional\Service;

use Hn\McpServer\Service\SiteInformationService;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The domain list in the GetPage tool description names the hosts GetPage
 * resolves URLs against: the bases of all sites and their languages, as the
 * current application context ("Testing" here) resolves their baseVariants.
 */
class SiteInformationServiceDomainsTest extends FunctionalTestCase
{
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

        $this->importCSVDataSet(__DIR__ . '/../Fixtures/pages.csv');

        $this->writeSiteConfiguration('main-site', [
            'rootPageId' => 1,
            'base' => 'https://www.example.com/',
            'baseVariants' => [
                ['base' => 'https://stage.example.com/', 'condition' => 'applicationContext == "Testing"'],
                ['base' => 'https://www.production.example/', 'condition' => 'applicationContext == "Production"'],
            ],
            'languages' => [
                $this->language(0, 'English', 'en_US.UTF-8', '/'),
                // A host of its own, with a variant of its own
                $this->language(1, 'Deutsch', 'de_DE.UTF-8', 'https://www.example.de/', [
                    ['base' => 'https://stage.example.de/', 'condition' => 'applicationContext == "Testing"'],
                ]),
                $this->language(2, 'Français', 'fr_FR.UTF-8', '/fr/'),
            ],
        ]);
        $this->writeSiteConfiguration('second-site', [
            'rootPageId' => 2,
            'base' => 'https://www.second.example/',
            // Shares its host with the first site's resolved base
            'baseVariants' => [
                ['base' => 'https://stage.example.com/second/', 'condition' => 'applicationContext == "Testing"'],
            ],
            'languages' => [
                $this->language(0, 'English', 'en_US.UTF-8', '/'),
            ],
        ]);
    }

    public function testListsTheResolvedHostsOfAllSitesAndLanguagesOnce(): void
    {
        $domains = GeneralUtility::makeInstance(SiteInformationService::class)->getAllDomains();
        sort($domains);

        $this->assertSame(['stage.example.com', 'stage.example.de'], $domains);
    }

    /**
     * @param list<array{base: string, condition: string}> $baseVariants
     * @return array<string, mixed>
     */
    private function language(int $languageId, string $title, string $locale, string $base, array $baseVariants = []): array
    {
        return [
            'title' => $title,
            'enabled' => true,
            'languageId' => $languageId,
            'base' => $base,
            'baseVariants' => $baseVariants,
            'locale' => $locale,
        ];
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function writeSiteConfiguration(string $identifier, array $configuration): void
    {
        $siteDirectory = $this->instancePath . '/typo3conf/sites/' . $identifier;
        GeneralUtility::mkdir_deep($siteDirectory);
        GeneralUtility::writeFile($siteDirectory . '/config.yaml', Yaml::dump($configuration, 99, 2), true);
    }
}

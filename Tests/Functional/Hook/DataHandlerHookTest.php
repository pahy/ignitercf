<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Tests\Functional\Hook;

use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\SiteConfiguration;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Runs the real DataHandler against a test database and records the Cloudflare requests
 * (a Guzzle middleware answers instead of the network; nothing leaves the test).
 */
final class DataHandlerHookTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [__DIR__ . '/../../..'];

    protected array $coreExtensionsToLoad = ['backend', 'frontend', 'extbase', 'fluid', 'install'];

    /** @var list<array{method: string, uri: string, body: array}> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();

        putenv('IGNITERCF_ZONE_ID=zone-test');
        putenv('IGNITERCF_API_TOKEN=token-test-0123456789abcdef');
        putenv('IGNITERCF_ALLOW_IN_DEVELOPMENT=1');
        putenv('IGNITERCF_LOG_LEVEL=none');

        $this->importCSVDataSet(__DIR__ . '/../Fixtures/pages.csv');
        $siteConfiguration = [
            'rootPageId' => 1,
            'base' => 'https://example.com/',
            'languages' => [
                ['languageId' => 0, 'title' => 'DE', 'locale' => 'de_DE.UTF-8', 'base' => '/'],
            ],
        ];
        // TYPO3 13 introduced SiteWriter; TYPO3 12 writes through SiteConfiguration
        $writer = class_exists(SiteWriter::class)
            ? GeneralUtility::makeInstance(SiteWriter::class)
            : GeneralUtility::makeInstance(SiteConfiguration::class);
        $writer->write('main', $siteConfiguration);
        $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->create('default');

        // TYPO3 pushes every entry of HTTP/handler as Guzzle middleware. This one answers
        // api.cloudflare.com itself, so no request ever leaves the test.
        $this->requests = [];
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = [
            function (callable $handler): callable {
                return function (RequestInterface $request, array $options): PromiseInterface {
                    $this->requests[] = [
                        'method' => $request->getMethod(),
                        'uri' => (string)$request->getUri(),
                        'body' => json_decode((string)$request->getBody(), true) ?? [],
                    ];

                    return new FulfilledPromise(new Response(200, [], '{"success":true,"result":{"id":"x"}}'));
                };
            },
        ];
    }

    protected function tearDown(): void
    {
        foreach (['IGNITERCF_ZONE_ID', 'IGNITERCF_API_TOKEN', 'IGNITERCF_ALLOW_IN_DEVELOPMENT', 'IGNITERCF_LOG_LEVEL'] as $name) {
            putenv($name);
        }
        parent::tearDown();
    }

    /** @return list<string> all URLs sent to Cloudflare, sorted */
    private function purgedUrls(): array
    {
        $urls = [];
        foreach ($this->requests as $request) {
            foreach ($request['body']['files'] ?? [] as $url) {
                $urls[] = $url;
            }
        }
        sort($urls);

        return array_values(array_unique($urls));
    }

    private function runDataHandler(array $datamap, array $cmdmap = []): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($datamap, $cmdmap);
        if ($datamap !== []) {
            $dataHandler->process_datamap();
        }
        if ($cmdmap !== []) {
            $dataHandler->process_cmdmap();
        }
        self::assertSame([], $dataHandler->errorLog);
    }

    #[Test]
    public function changingContentPurgesOnlyItsPage(): void
    {
        $this->runDataHandler(['tt_content' => [10 => ['header' => 'Neu']]]);

        self::assertSame(['https://example.com/haus'], $this->purgedUrls());
    }

    #[Test]
    public function hidingAPagePurgesItAndItsParent(): void
    {
        $this->runDataHandler(['pages' => [3 => ['hidden' => 1]]]);

        self::assertSame(
            ['https://example.com/haus', 'https://example.com/haus/geschichte'],
            $this->purgedUrls()
        );
    }

    #[Test]
    public function changingTheSlugPurgesTheOldUrl(): void
    {
        $this->runDataHandler(['pages' => [3 => ['slug' => '/haus/chronik']]]);

        self::assertContains('https://example.com/haus/geschichte', $this->purgedUrls());
        self::assertContains('https://example.com/haus', $this->purgedUrls(), 'parent menu');
    }

    #[Test]
    public function aSeoOnlyChangePurgesJustThePage(): void
    {
        $this->runDataHandler(['pages' => [3 => ['description' => 'nur SEO']]]);

        self::assertSame(['https://example.com/haus/geschichte'], $this->purgedUrls());
    }

    #[Test]
    public function deletingAPagePurgesItsUrlAndTheParent(): void
    {
        $this->runDataHandler([], ['pages' => [3 => ['delete' => 1]]]);

        self::assertSame(
            ['https://example.com/haus', 'https://example.com/haus/geschichte'],
            $this->purgedUrls()
        );
    }

    #[Test]
    public function movingContentPurgesOldAndNewPage(): void
    {
        $this->runDataHandler([], ['tt_content' => [10 => ['move' => 4]]]);

        self::assertSame(['https://example.com/haus', 'https://example.com/service'], $this->purgedUrls());
    }

    #[Test]
    public function oneSaveSendsOnePurgeRequestPerBatch(): void
    {
        $this->runDataHandler([
            'tt_content' => [10 => ['header' => 'Neu']],
            'pages' => [4 => ['title' => 'Service neu']],
        ]);

        self::assertCount(1, $this->requests, 'all affected URLs go out in one batched request');
    }

    #[Test]
    public function nothingIsPurgedInTheDevelopmentContextByDefault(): void
    {
        putenv('IGNITERCF_ALLOW_IN_DEVELOPMENT');
        // The testing framework runs in Testing context; emulate Development
        \TYPO3\CMS\Core\Core\Environment::initialize(
            new \TYPO3\CMS\Core\Core\ApplicationContext('Development'),
            \TYPO3\CMS\Core\Core\Environment::isCli(),
            \TYPO3\CMS\Core\Core\Environment::isComposerMode(),
            \TYPO3\CMS\Core\Core\Environment::getProjectPath(),
            \TYPO3\CMS\Core\Core\Environment::getPublicPath(),
            \TYPO3\CMS\Core\Core\Environment::getVarPath(),
            \TYPO3\CMS\Core\Core\Environment::getConfigPath(),
            \TYPO3\CMS\Core\Core\Environment::getCurrentScript(),
            \TYPO3\CMS\Core\Core\Environment::isWindows() ? 'WINDOWS' : 'UNIX'
        );

        $this->runDataHandler(['tt_content' => [10 => ['header' => 'Neu']]]);

        self::assertSame([], $this->requests);
    }
}

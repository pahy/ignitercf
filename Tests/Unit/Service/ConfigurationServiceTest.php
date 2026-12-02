<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Tests\Unit\Service;

use Pahy\Ignitercf\Service\ConfigurationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\ApplicationContext;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ConfigurationServiceTest extends UnitTestCase
{
    protected bool $resetSingletonInstances = true;

    private function createService(array $extConf = []): ConfigurationService
    {
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn($extConf);

        return new ConfigurationService($extensionConfiguration);
    }

    private function setContext(string $context): void
    {
        Environment::initialize(
            new ApplicationContext($context),
            true,
            false,
            '/tmp',
            '/tmp',
            '/tmp/var',
            '/tmp/config',
            '/tmp/index.php',
            'UNIX'
        );
    }

    protected function tearDown(): void
    {
        putenv('IGNITERCF_ALLOW_IN_DEVELOPMENT');
        putenv('IGNITERCF_ENABLED');
        parent::tearDown();
    }

    #[Test]
    public function isDisabledInDevelopmentContextByDefault(): void
    {
        $this->setContext('Development');

        self::assertFalse($this->createService(['enabled' => '1'])->isEnabled());
    }

    #[Test]
    public function isDisabledInNestedDevelopmentContext(): void
    {
        $this->setContext('Development/Docker');

        self::assertFalse($this->createService(['enabled' => '1'])->isEnabled());
    }

    #[Test]
    public function isEnabledInDevelopmentWhenExplicitlyAllowed(): void
    {
        $this->setContext('Development');

        self::assertTrue($this->createService(['enabled' => '1', 'allowInDevelopment' => '1'])->isEnabled());
    }

    #[Test]
    public function developmentOverrideViaEnvironmentVariable(): void
    {
        $this->setContext('Development');
        putenv('IGNITERCF_ALLOW_IN_DEVELOPMENT=1');

        self::assertTrue($this->createService(['enabled' => '1'])->isEnabled());
    }

    #[Test]
    #[DataProvider('productionLikeContexts')]
    public function isEnabledInNonDevelopmentContexts(string $context): void
    {
        $this->setContext($context);

        self::assertTrue($this->createService(['enabled' => '1'])->isEnabled());
    }

    public static function productionLikeContexts(): array
    {
        return [
            'Production' => ['Production'],
            'Production/Staging' => ['Production/Staging'],
            'Testing' => ['Testing'],
        ];
    }

    #[Test]
    public function globalDisableWinsInProduction(): void
    {
        $this->setContext('Production');

        self::assertFalse($this->createService(['enabled' => '0'])->isEnabled());
    }

    #[Test]
    public function reportsDevelopmentGuardActive(): void
    {
        $this->setContext('Development');
        $service = $this->createService(['enabled' => '1']);

        self::assertTrue($service->isBlockedByDevelopmentContext());
        self::assertFalse($service->isEnabled());
    }

    #[Test]
    public function maskedTokenNeverContainsAnyTokenCharacters(): void
    {
        self::assertSame('', ConfigurationService::maskToken(''));
        self::assertStringNotContainsString('abcd', ConfigurationService::maskToken('abcdefghijklmnop'));
        self::assertSame('***', ConfigurationService::maskToken('abcdefghijklmnop'));
    }
}

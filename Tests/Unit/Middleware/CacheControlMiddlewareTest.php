<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Tests\Unit\Middleware;

use Pahy\Ignitercf\Middleware\CacheControlMiddleware;
use Pahy\Ignitercf\Service\ConfigurationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class CacheControlMiddlewareTest extends UnitTestCase
{
    private const NO_STORE = 'no-store, private, max-age=0, must-revalidate';

    private function process(array $cookies, bool $enabled = true): ResponseInterface
    {
        $configurationService = $this->createMock(ConfigurationService::class);
        $configurationService->method('isMiddlewareEnabled')->willReturn($enabled);

        $handler = new class () implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                return (new Response())->withHeader('Cache-Control', 'public, max-age=300');
            }
        };

        return (new CacheControlMiddleware($configurationService))
            ->process((new ServerRequest('https://example.com/'))->withCookieParams($cookies), $handler);
    }

    #[Test]
    #[DataProvider('sessionCookies')]
    public function sessionsAreNeverCached(string $cookie): void
    {
        self::assertSame(self::NO_STORE, $this->process([$cookie => 'abc'])->getHeaderLine('Cache-Control'));
    }

    public static function sessionCookies(): array
    {
        return [
            'backend user preview' => ['be_typo_user'],
            'frontend user (personalised content)' => ['fe_typo_user'],
        ];
    }

    #[Test]
    public function anonymousVisitorsKeepTheOriginalHeader(): void
    {
        self::assertSame('public, max-age=300', $this->process([])->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function emptyCookieValueDoesNotCount(): void
    {
        self::assertSame('public, max-age=300', $this->process(['fe_typo_user' => ''])->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function disabledMiddlewareDoesNothing(): void
    {
        self::assertSame(
            'public, max-age=300',
            $this->process(['be_typo_user' => 'abc'], false)->getHeaderLine('Cache-Control')
        );
    }
}

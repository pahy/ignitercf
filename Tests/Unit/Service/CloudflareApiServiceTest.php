<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Tests\Unit\Service;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Pahy\Ignitercf\Exception\CloudflareException;
use Pahy\Ignitercf\Service\CloudflareApiService;
use Pahy\Ignitercf\Service\CloudflareLogService;
use Pahy\Ignitercf\Service\ConfigurationService;
use Pahy\Ignitercf\Service\TranslationService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Testable subclass: records backoff delays instead of sleeping.
 */
class RecordingCloudflareApiService extends CloudflareApiService
{
    /** @var list<int> */
    public array $sleeps = [];

    protected function sleepMilliseconds(int $milliseconds): void
    {
        $this->sleeps[] = $milliseconds;
    }
}

final class CloudflareApiServiceTest extends UnitTestCase
{
    private RequestFactory&MockObject $requestFactory;
    private CloudflareLogService&MockObject $logService;
    private ConfigurationService&MockObject $configurationService;
    private RecordingCloudflareApiService $subject;
    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requestFactory = $this->createMock(RequestFactory::class);
        $this->logService = $this->createMock(CloudflareLogService::class);
        $this->configurationService = $this->createMock(ConfigurationService::class);
        $this->configurationService->method('getZoneIdForSite')->willReturn('zone123');
        $this->configurationService->method('getApiTokenForSite')->willReturn('secret-token-value');
        $this->configurationService->method('getHttpTimeout')->willReturn(7);
        $this->configurationService->method('getHttpRetries')->willReturn(2);

        $this->subject = new RecordingCloudflareApiService(
            $this->requestFactory,
            $this->configurationService,
            $this->logService,
            $this->translation()
        );
        $this->site = new Site('main', 1, ['base' => 'https://example.com/', 'languages' => []]);
    }

    /** Returns the label key (and arguments) instead of a translated text */
    private function translation(): TranslationService&MockObject
    {
        $translation = $this->createMock(TranslationService::class);
        $translation->method('translate')->willReturnCallback(
            static fn(string $key, array $args = []): string => $key . ($args ? ':' . implode(',', $args) : '')
        );

        return $translation;
    }

    private static function json(array $data, int $status = 200, array $headers = []): Response
    {
        return new Response($status, $headers, json_encode($data, JSON_THROW_ON_ERROR));
    }

    private static function ok(): Response
    {
        return self::json(['success' => true, 'result' => ['id' => 'x']]);
    }

    #[Test]
    public function purgeSendsTimeoutAndDisablesHttpErrorExceptions(): void
    {
        $this->requestFactory->expects(self::once())->method('request')
            ->with(
                'https://api.cloudflare.com/client/v4/zones/zone123/purge_cache',
                'POST',
                self::callback(static function (array $options): bool {
                    return $options['timeout'] === 7
                        && $options['connect_timeout'] === 7
                        && $options['http_errors'] === false
                        && $options['headers']['Authorization'] === 'Bearer secret-token-value'
                        && json_decode($options['body'], true) === ['files' => ['https://example.com/a']];
                })
            )
            ->willReturn(self::ok());

        self::assertTrue($this->subject->purgeUrls(['https://example.com/a'], $this->site, [1]));
        self::assertSame([], $this->subject->sleeps);
    }

    #[Test]
    public function retriesAfterRateLimitAndHonoursRetryAfter(): void
    {
        $this->requestFactory->expects(self::exactly(2))->method('request')
            ->willReturnOnConsecutiveCalls(
                self::json(['success' => false], 429, ['Retry-After' => '2']),
                self::ok()
            );

        self::assertTrue($this->subject->purgeEverything($this->site));
        self::assertSame([2000], $this->subject->sleeps);
    }

    #[Test]
    public function retryAfterIsCapped(): void
    {
        $this->requestFactory->method('request')->willReturnOnConsecutiveCalls(
            self::json(['success' => false], 429, ['Retry-After' => '3600']),
            self::ok()
        );

        $this->subject->purgeEverything($this->site);

        self::assertSame([5000], $this->subject->sleeps);
    }

    #[Test]
    public function retriesServerErrorsWithExponentialBackoffThenFails(): void
    {
        $this->requestFactory->expects(self::exactly(3))->method('request')
            ->willReturn(self::json(['success' => false], 503));
        $this->logService->expects(self::once())->method('logError');

        try {
            $this->subject->purgeEverything($this->site);
            self::fail('CloudflareException expected');
        } catch (CloudflareException $e) {
            self::assertStringContainsString('503', $e->getMessage());
        }

        self::assertSame([500, 1000], $this->subject->sleeps);
    }

    #[Test]
    public function retriesNetworkErrors(): void
    {
        $this->requestFactory->expects(self::exactly(2))->method('request')
            ->willReturnCallback(function () {
                static $call = 0;
                if (++$call === 1) {
                    throw new ConnectException('timeout', new Request('POST', '/'));
                }
                return self::ok();
            });

        self::assertTrue($this->subject->purgeEverything($this->site));
        self::assertCount(1, $this->subject->sleeps);
    }

    #[Test]
    public function doesNotRetryClientErrors(): void
    {
        $this->requestFactory->expects(self::once())->method('request')
            ->willReturn(self::json(['success' => false, 'errors' => [['message' => 'forbidden']]], 403));

        $this->expectException(CloudflareException::class);

        try {
            $this->subject->purgeEverything($this->site);
        } finally {
            self::assertSame([], $this->subject->sleeps);
        }
    }

    #[Test]
    public function errorMessagesNeverContainTheToken(): void
    {
        $this->requestFactory->method('request')
            ->willThrowException(new \RuntimeException('failed for Bearer secret-token-value-12345678'));

        try {
            $this->subject->purgeEverything($this->site);
            self::fail('CloudflareException expected');
        } catch (CloudflareException $e) {
            self::assertStringNotContainsString('secret-token-value', $e->getMessage());
        }
    }

    #[Test]
    public function verifyTokenUsesUserEndpointByDefault(): void
    {
        $this->requestFactory->expects(self::once())->method('request')
            ->with('https://api.cloudflare.com/client/v4/user/tokens/verify', 'GET', self::anything())
            ->willReturn(self::json(['success' => true, 'result' => ['status' => 'active']]));

        self::assertTrue($this->subject->verifyToken($this->site)['valid']);
    }

    #[Test]
    public function verifyTokenUsesAccountEndpointWhenAccountIdIsConfigured(): void
    {
        $configurationService = $this->createMock(ConfigurationService::class);
        $configurationService->method('getApiTokenForSite')->willReturn('t');
        $configurationService->method('getAccountIdForSite')->willReturn('acc42');
        $configurationService->method('getHttpTimeout')->willReturn(5);
        $configurationService->method('getHttpRetries')->willReturn(0);

        $this->requestFactory->expects(self::once())->method('request')
            ->with('https://api.cloudflare.com/client/v4/accounts/acc42/tokens/verify', 'GET', self::anything())
            ->willReturn(self::json(['success' => true, 'result' => ['status' => 'active']]));

        $subject = new RecordingCloudflareApiService(
            $this->requestFactory,
            $configurationService,
            $this->logService,
            $this->translation()
        );

        self::assertTrue($subject->verifyToken($this->site)['valid']);
    }

    #[Test]
    public function invalidUserTokenHintsAtAccountIdForAccountOwnedTokens(): void
    {
        $this->requestFactory->method('request')
            ->willReturn(self::json(['success' => false, 'errors' => [['message' => 'Invalid API Token']]], 401));

        $result = $this->subject->verifyToken($this->site);

        self::assertFalse($result['valid']);
        self::assertStringContainsString('api.token.accountHint', $result['message']);
    }

    #[Test]
    public function zoneNotFoundIsReportedAsSuchNotAsConnectionError(): void
    {
        $this->requestFactory->method('request')->willReturnCallback(
            static fn(string $url): Response => str_contains($url, '/tokens/verify')
                ? self::json(['success' => true, 'result' => ['status' => 'active']])
                : self::json(['success' => false, 'errors' => [['message' => 'x']]], 404)
        );

        $result = $this->subject->testConnection($this->site);

        self::assertSame('not_found', $result['zone']['status']);
    }
}

<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Service;

use GuzzleHttp\Exception\TransferException;
use Pahy\Ignitercf\Exception\CloudflareException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Service for Cloudflare API v4 communication
 *
 * All requests go through request(), which applies timeouts, disables Guzzle's HTTP-error
 * exceptions (status codes are evaluated here) and retries transient failures (HTTP 429, 5xx,
 * network errors) with backoff. Purge requests are idempotent, so retrying is safe.
 */
class CloudflareApiService implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    private const API_ENDPOINT = 'https://api.cloudflare.com/client/v4/zones/%s/purge_cache';
    private const API_ZONE_DETAILS = 'https://api.cloudflare.com/client/v4/zones/%s';
    private const API_VERIFY_TOKEN = 'https://api.cloudflare.com/client/v4/user/tokens/verify';
    private const API_VERIFY_ACCOUNT_TOKEN = 'https://api.cloudflare.com/client/v4/accounts/%s/tokens/verify';
    private const MAX_URLS_PER_REQUEST = 30;
    private const BACKOFF_BASE_MS = 500;
    private const MAX_RETRY_AFTER_SECONDS = 5;

    public function __construct(
        private readonly RequestFactory $requestFactory,
        private readonly ConfigurationService $configurationService,
        private readonly CloudflareLogService $cloudflareLogService,
        private readonly TranslationService $translationService
    ) {}

    /**
     * Purge specific URLs from Cloudflare cache
     *
     * @param array<string> $urls URLs to purge
     * @param Site $site Site configuration containing Cloudflare settings
     * @param array<int> $pageIds Page UIDs being purged (for logging)
     * @return bool True on success
     * @throws CloudflareException On API errors
     */
    public function purgeUrls(array $urls, Site $site, array $pageIds = []): bool
    {
        if (empty($urls)) {
            return true;
        }

        if (count($urls) > self::MAX_URLS_PER_REQUEST) {
            throw new \InvalidArgumentException(
                sprintf('Max. %d URLs per request allowed, got %d', self::MAX_URLS_PER_REQUEST, count($urls))
            );
        }

        $config = $this->getCloudflareConfig($site);

        return $this->sendPurgeRequest(
            zoneId: $config['zoneId'],
            apiToken: $config['apiToken'],
            body: json_encode(['files' => array_values($urls)], JSON_THROW_ON_ERROR),
            logType: 'purge_urls',
            siteIdentifier: $site->getIdentifier(),
            urls: $urls,
            pageIds: $pageIds
        );
    }

    /**
     * Purge entire Cloudflare cache for a zone
     *
     * @return bool True on success
     * @throws CloudflareException On API errors
     */
    public function purgeEverything(Site $site): bool
    {
        $config = $this->getCloudflareConfig($site);

        return $this->sendPurgeRequest(
            zoneId: $config['zoneId'],
            apiToken: $config['apiToken'],
            body: json_encode(['purge_everything' => true], JSON_THROW_ON_ERROR),
            logType: 'purge_everything',
            siteIdentifier: $site->getIdentifier(),
            urls: []
        );
    }

    /**
     * Verify API token validity with Cloudflare
     *
     * User-owned tokens are verified via /user/tokens/verify. Account-owned tokens are rejected
     * by that endpoint and need /accounts/{id}/tokens/verify, which is used when an account ID
     * is configured (IGNITERCF_ACCOUNT_ID or site config cloudflare.accountId).
     *
     * @return array{valid: bool, status: string, message: string, expires_on?: string|null}
     */
    public function verifyToken(Site $site): array
    {
        $apiToken = $this->configurationService->getApiTokenForSite($site);

        if (empty($apiToken)) {
            return [
                'valid' => false,
                'status' => 'not_configured',
                'message' => $this->translationService->translate('api.token.notConfigured'),
            ];
        }

        $accountId = $this->configurationService->getAccountIdForSite($site);
        $url = $accountId !== ''
            ? sprintf(self::API_VERIFY_ACCOUNT_TOKEN, rawurlencode($accountId))
            : self::API_VERIFY_TOKEN;

        try {
            $response = $this->request('GET', $url, $apiToken);
            $data = $this->decode($response);

            if ($data === null || $response->getStatusCode() !== 200 || ($data['success'] ?? false) !== true) {
                $message = $this->firstErrorMessage($data)
                    ?? $this->translationService->translate('api.token.verificationFailed');
                if ($accountId === '') {
                    $message .= ' ' . $this->translationService->translate('api.token.accountHint');
                }

                return ['valid' => false, 'status' => 'invalid', 'message' => $message];
            }

            $result = $data['result'] ?? [];
            $tokenStatus = $result['status'] ?? 'unknown';

            if ($tokenStatus !== 'active') {
                return [
                    'valid' => false,
                    'status' => $tokenStatus,
                    'message' => $this->translationService->translate('api.token.status', [$tokenStatus]),
                ];
            }

            return [
                'valid' => true,
                'status' => 'active',
                'message' => $this->translationService->translate('api.token.valid'),
                'expires_on' => $result['expires_on'] ?? null,
            ];
        } catch (\Throwable $e) {
            return [
                'valid' => false,
                'status' => 'error',
                'message' => $this->translationService->translate('api.connectionFailed', [$this->maskSensitiveData($e->getMessage())]),
            ];
        }
    }

    /**
     * Test full connection to Cloudflare (token + zone access)
     *
     * @return array{success: bool, token: array, zone: array, responseTimeMs: float}
     */
    public function testConnection(Site $site): array
    {
        $startTime = microtime(true);
        $result = [
            'success' => false,
            'token' => ['valid' => false, 'status' => 'not_tested', 'message' => ''],
            'zone' => ['valid' => false, 'status' => 'not_tested', 'message' => '', 'name' => ''],
            'responseTimeMs' => 0,
        ];

        $zoneId = $this->configurationService->getZoneIdForSite($site);
        $apiToken = $this->configurationService->getApiTokenForSite($site);

        if (empty($apiToken)) {
            $result['token'] = [
                'valid' => false,
                'status' => 'not_configured',
                'message' => $this->translationService->translate('api.token.notConfigured'),
            ];
            $result['responseTimeMs'] = (microtime(true) - $startTime) * 1000;
            return $result;
        }

        if (empty($zoneId)) {
            $result['token'] = [
                'valid' => false,
                'status' => 'skipped',
                'message' => $this->translationService->translate('api.token.skipped'),
            ];
            $result['zone'] = [
                'valid' => false,
                'status' => 'not_configured',
                'message' => $this->translationService->translate('api.zone.notConfigured'),
                'name' => '',
            ];
            $result['responseTimeMs'] = (microtime(true) - $startTime) * 1000;
            return $result;
        }

        $tokenResult = $this->verifyToken($site);
        $result['token'] = $tokenResult;

        if (!$tokenResult['valid']) {
            $result['responseTimeMs'] = (microtime(true) - $startTime) * 1000;
            return $result;
        }

        $zoneResult = $this->verifyZoneAccess($zoneId, $apiToken);
        $result['zone'] = $zoneResult;

        $result['success'] = $tokenResult['valid'] && $zoneResult['valid'];
        $result['responseTimeMs'] = (microtime(true) - $startTime) * 1000;

        return $result;
    }

    /**
     * @return array{valid: bool, status: string, message: string, name: string}
     */
    private function verifyZoneAccess(string $zoneId, string $apiToken): array
    {
        $invalid = static fn(string $status, string $message): array => [
            'valid' => false,
            'status' => $status,
            'message' => $message,
            'name' => '',
        ];

        try {
            $response = $this->request('GET', sprintf(self::API_ZONE_DETAILS, rawurlencode($zoneId)), $apiToken);
            $statusCode = $response->getStatusCode();
            $data = $this->decode($response);

            if ($statusCode === 404) {
                return $invalid('not_found', $this->translationService->translate('api.zone.notFound'));
            }

            if ($statusCode === 403) {
                return $invalid('forbidden', $this->translationService->translate('api.zone.forbidden'));
            }

            if ($data === null) {
                return $invalid('invalid_response', $this->translationService->translate('api.zone.invalidResponse'));
            }

            if ($statusCode !== 200 || ($data['success'] ?? false) !== true) {
                return $invalid(
                    'error',
                    $this->firstErrorMessage($data) ?? $this->translationService->translate('api.zone.verificationFailed')
                );
            }

            $zoneName = $data['result']['name'] ?? 'Unknown';

            return [
                'valid' => true,
                'status' => $data['result']['status'] ?? 'unknown',
                'message' => $this->translationService->translate('api.zone.accessible', [$zoneName]),
                'name' => $zoneName,
            ];
        } catch (\Throwable $e) {
            return $invalid(
                'error',
                $this->translationService->translate('api.connectionFailed', [$this->maskSensitiveData($e->getMessage())])
            );
        }
    }

    /**
     * @return array{zoneId: string, apiToken: string}
     * @throws CloudflareException If configuration is missing
     */
    private function getCloudflareConfig(Site $site): array
    {
        $this->configurationService->validateSiteConfiguration($site);

        return [
            'zoneId' => $this->configurationService->getZoneIdForSite($site),
            'apiToken' => $this->configurationService->getApiTokenForSite($site),
        ];
    }

    /**
     * Send purge request to Cloudflare API and log the outcome
     *
     * @param array<string> $urls URLs for logging
     * @param array<int> $pageIds Page UIDs for logging
     * @throws CloudflareException On API errors
     */
    private function sendPurgeRequest(
        string $zoneId,
        string $apiToken,
        string $body,
        string $logType,
        string $siteIdentifier,
        array $urls,
        array $pageIds = []
    ): bool {
        $startTime = microtime(true);
        $statusCode = 0;
        $responseBody = '';

        try {
            $response = $this->request(
                'POST',
                sprintf(self::API_ENDPOINT, rawurlencode($zoneId)),
                $apiToken,
                $body
            );
            $statusCode = $response->getStatusCode();
            $responseBody = (string)$response->getBody();
            $data = json_decode($responseBody, true);

            if ($statusCode === 200 && is_array($data) && ($data['success'] ?? false) === true) {
                $this->cloudflareLogService->logSuccess(
                    $logType,
                    $zoneId,
                    $siteIdentifier,
                    $urls,
                    (microtime(true) - $startTime) * 1000,
                    $pageIds
                );

                return true;
            }

            $errorMessage = match (true) {
                $statusCode !== 200 => sprintf('API request failed with status %d', $statusCode),
                !is_array($data) => 'Invalid JSON response from Cloudflare API',
                default => 'API returned success=false: ' . json_encode($data['errors'] ?? []),
            };
            $previous = null;
        } catch (\Throwable $e) {
            $errorMessage = 'Cloudflare API request failed: ' . $this->maskSensitiveData($e->getMessage());
            $previous = $e;
        }

        $this->cloudflareLogService->logError(
            $logType,
            $zoneId,
            $siteIdentifier,
            $urls,
            $errorMessage,
            (microtime(true) - $startTime) * 1000,
            $pageIds
        );

        throw CloudflareException::fromApiError(
            $errorMessage,
            $statusCode,
            $responseBody,
            $zoneId,
            $siteIdentifier,
            $urls,
            $previous
        );
    }

    /**
     * Perform one API request with timeout and retry on transient failures
     *
     * @throws \Throwable The last error if all attempts failed with an exception
     */
    private function request(string $method, string $url, string $apiToken, ?string $body = null): ResponseInterface
    {
        $timeout = $this->configurationService->getHttpTimeout();
        $maxRetries = $this->configurationService->getHttpRetries();

        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $apiToken,
                'Content-Type' => 'application/json',
            ],
            'timeout' => $timeout,
            'connect_timeout' => $timeout,
            'http_errors' => false,
        ];
        if ($body !== null) {
            $options['body'] = $body;
        }

        for ($attempt = 0;; $attempt++) {
            try {
                $response = $this->requestFactory->request($url, $method, $options);
            } catch (TransferException $e) {
                if ($attempt >= $maxRetries) {
                    throw $e;
                }
                $this->logger?->warning('Cloudflare request failed, retrying', [
                    'attempt' => $attempt + 1,
                    'error' => $this->maskSensitiveData($e->getMessage()),
                ]);
                $this->sleepMilliseconds($this->backoffMilliseconds($attempt, null));
                continue;
            }

            $status = $response->getStatusCode();
            $transient = $status === 429 || $status >= 500;

            if (!$transient || $attempt >= $maxRetries) {
                return $response;
            }

            $this->logger?->warning('Cloudflare returned a transient error, retrying', [
                'attempt' => $attempt + 1,
                'status' => $status,
            ]);
            $this->sleepMilliseconds($this->backoffMilliseconds($attempt, $response));
        }
    }

    private function backoffMilliseconds(int $attempt, ?ResponseInterface $response): int
    {
        $retryAfter = $response?->getHeaderLine('Retry-After') ?? '';
        if ($retryAfter !== '' && ctype_digit($retryAfter)) {
            return min((int)$retryAfter, self::MAX_RETRY_AFTER_SECONDS) * 1000;
        }

        return self::BACKOFF_BASE_MS * (2 ** $attempt);
    }

    /**
     * Pause between retries (overridable for tests)
     */
    protected function sleepMilliseconds(int $milliseconds): void
    {
        usleep($milliseconds * 1000);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(ResponseInterface $response): ?array
    {
        $data = json_decode((string)$response->getBody(), true);

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private function firstErrorMessage(?array $data): ?string
    {
        $message = $data['errors'][0]['message'] ?? null;

        return is_string($message) && $message !== '' ? $message : null;
    }

    /**
     * Mask sensitive data in error messages (API tokens, URLs with parameters)
     */
    private function maskSensitiveData(string $message): string
    {
        $message = preg_replace('/Bearer\s+[a-zA-Z0-9._-]{20,}/', 'Bearer [REDACTED]', $message) ?? $message;

        return preg_replace('/(token|api_token|auth)=[a-zA-Z0-9._-]{10,}/i', '$1=[REDACTED]', $message) ?? $message;
    }
}

<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Controller;

use Pahy\Ignitercf\Service\CacheClearService;
use Pahy\Ignitercf\Service\CloudflareApiService;
use Pahy\Ignitercf\Service\ConfigurationService;
use Pahy\Ignitercf\Dto\PurgeResult;
use Pahy\Ignitercf\Service\TestStatusService;
use Pahy\Ignitercf\Service\TranslationService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * AJAX controller for cache purging and connection testing
 *
 * Responses reflect the real outcome: success is only reported when Cloudflare accepted the purge.
 */
final class CacheController
{
    public function __construct(
        private readonly CacheClearService $cacheClearService,
        private readonly CloudflareApiService $cloudflareApiService,
        private readonly ConfigurationService $configurationService,
        private readonly SiteFinder $siteFinder,
        private readonly TestStatusService $testStatusService,
        private readonly TranslationService $translationService,
    ) {}

    /**
     * AJAX: Purge single page (Context-Menu)
     */
    public function clearPageAction(ServerRequestInterface $request): ResponseInterface
    {
        $queryParams = $request->getQueryParams();
        $pageId = (int)($queryParams['pageId'] ?? 0);

        if ($pageId === 0) {
            return $this->failure($this->translationService->translate('ajax.invalidPageId'), 400);
        }

        if ($this->configurationService->isBlockedByDevelopmentContext()) {
            return $this->failure($this->translationService->translate('ajax.disabledInDevelopment'));
        }

        try {
            $result = $this->cacheClearService->clearCacheForPage($pageId);
        } catch (\Throwable $e) {
            return $this->failure(
                $this->translationService->translate('ajax.error', [$e->getMessage()]),
                500
            );
        }

        return $this->resultResponse(
            $result,
            $this->translationService->translate('ajax.pageCleared', [$pageId])
        );
    }

    /**
     * AJAX: Purge all zones (Cache-Dropdown)
     */
    public function clearAllAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->configurationService->isBlockedByDevelopmentContext()) {
            return $this->failure($this->translationService->translate('ajax.disabledInDevelopment'));
        }

        try {
            $result = $this->cacheClearService->clearAllZones();
        } catch (\Throwable $e) {
            return $this->failure(
                $this->translationService->translate('ajax.error', [$e->getMessage()]),
                500
            );
        }

        return $this->resultResponse($result, $this->translationService->translate('ajax.allCleared'));
    }

    /**
     * AJAX: Test Cloudflare connection for a specific site
     */
    public function testConnectionAction(ServerRequestInterface $request): ResponseInterface
    {
        $params = $request->getQueryParams();
        $siteIdentifier = $params['site'] ?? '';

        if (empty($siteIdentifier)) {
            return $this->failure($this->translationService->translate('ajax.siteRequired'), 400);
        }

        try {
            $site = $this->siteFinder->getSiteByIdentifier($siteIdentifier);

            // Full connection test (token + zone)
            $result = $this->cloudflareApiService->testConnection($site);

            // Record test status
            if ($result['success']) {
                $this->testStatusService->recordSuccessfulTest($siteIdentifier);
            } else {
                $this->testStatusService->recordFailedTest($siteIdentifier);
            }

            return new JsonResponse([
                'success' => $result['success'],
                'token' => $result['token'],
                'zone' => $result['zone'],
                'responseTimeMs' => round($result['responseTimeMs'], 0),
            ]);
        } catch (SiteNotFoundException) {
            return $this->failure($this->translationService->translate('ajax.siteNotFound', [$siteIdentifier]), 404);
        } catch (\Throwable $e) {
            $message = $this->translationService->translate('ajax.connectionFailed', [$e->getMessage()]);

            return new JsonResponse([
                'success' => false,
                'message' => $message,
                'token' => ['valid' => false, 'status' => 'error', 'message' => $e->getMessage()],
                'zone' => ['valid' => false, 'status' => 'error', 'message' => '', 'name' => ''],
                'responseTimeMs' => 0,
            ], 500);
        }
    }

    private function resultResponse(PurgeResult $result, string $successMessage): ResponseInterface
    {
        if ($result->hasErrors()) {
            return $this->failure(
                $this->translationService->translate('ajax.purgeFailed', [implode('; ', $result->errors)]),
                502
            );
        }

        if ($result->isEmpty()) {
            return $this->failure($this->translationService->translate('ajax.nothingPurged'));
        }

        return new JsonResponse(['success' => true, 'message' => $successMessage]);
    }

    private function failure(string $message, int $status = 200): ResponseInterface
    {
        return new JsonResponse(['success' => false, 'message' => $message], $status);
    }
}

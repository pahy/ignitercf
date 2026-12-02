<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Service;

use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;

/**
 * Resolves labels from the extension's locallang.xlf.
 *
 * Uses the backend user's language when available ($GLOBALS['LANG']) and the default
 * language otherwise (CLI, Scheduler).
 */
class TranslationService
{
    private const LANGUAGE_FILE = 'LLL:EXT:ignitercf/Resources/Private/Language/locallang.xlf:';

    public function __construct(
        private readonly LanguageServiceFactory $languageServiceFactory
    ) {}

    /**
     * @param string $key Label key from locallang.xlf
     * @param array<int, string|int|float> $arguments sprintf arguments
     * @return string The translated label, or the key itself if the label is missing
     */
    public function translate(string $key, array $arguments = []): string
    {
        $languageService = $GLOBALS['LANG'] ?? null;
        if (!$languageService instanceof LanguageService) {
            $languageService = $this->languageServiceFactory->create('default');
        }

        $label = $languageService->sL(self::LANGUAGE_FILE . $key);
        if ($label === '') {
            return $key;
        }

        return $arguments === [] ? $label : vsprintf($label, $arguments);
    }
}

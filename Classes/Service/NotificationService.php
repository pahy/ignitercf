<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Service;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\ApplicationType;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageQueue;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;

/**
 * Service for displaying backend notifications (toast messages)
 */
class NotificationService implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function __construct(
        private readonly FlashMessageService $flashMessageService,
        private readonly ConfigurationService $configurationService,
        private readonly TranslationService $translationService
    ) {}

    /**
     * Show success notification for cache purge
     *
     * @param int $urlCount Number of URLs purged
     * @param string $siteIdentifier Site identifier
     */
    public function notifyPurgeSuccess(int $urlCount, string $siteIdentifier = ''): void
    {
        if (!$this->shouldShowNotifications()) {
            return;
        }

        $title = $this->translationService->translate('notification.title');
        $message = $urlCount === 1
            ? $this->translationService->translate('notification.purgedOne')
            : $this->translationService->translate('notification.purgedMany', [$urlCount]);

        if ($siteIdentifier !== '') {
            $message .= sprintf(' (%s)', $siteIdentifier);
        }

        $this->addNotification($title, $message, ContextualFeedbackSeverity::OK);
    }

    /**
     * Show error notification for cache purge failure
     *
     * @param string $errorMessage Error message
     * @param string $siteIdentifier Site identifier
     */
    public function notifyPurgeError(string $errorMessage, string $siteIdentifier = ''): void
    {
        if (!$this->shouldShowNotifications()) {
            return;
        }

        $title = $this->translationService->translate('notification.errorTitle');
        $message = $this->translationService->translate('notification.purgeFailed');

        if ($siteIdentifier !== '') {
            $message .= sprintf(' (%s)', $siteIdentifier);
        }

        $message .= ': ' . $this->truncateMessage($errorMessage, 100);

        $this->addNotification($title, $message, ContextualFeedbackSeverity::ERROR);
    }

    /**
     * Show info notification
     *
     * @param string $title Notification title
     * @param string $message Notification message
     */
    public function notifyInfo(string $title, string $message): void
    {
        if (!$this->shouldShowNotifications()) {
            return;
        }

        $this->addNotification($title, $message, ContextualFeedbackSeverity::INFO);
    }

    /**
     * Show warning notification
     *
     * @param string $title Notification title
     * @param string $message Notification message
     */
    public function notifyWarning(string $title, string $message): void
    {
        if (!$this->shouldShowNotifications()) {
            return;
        }

        $this->addNotification($title, $message, ContextualFeedbackSeverity::WARNING);
    }

    /**
     * Add notification to the queue
     */
    private function addNotification(
        string $title,
        string $message,
        ContextualFeedbackSeverity $severity
    ): void {
        try {
            $flashMessage = new FlashMessage(
                $message,
                $title,
                $severity,
                true // Store in session
            );

            $queue = $this->flashMessageService->getMessageQueueByIdentifier(
                FlashMessageQueue::NOTIFICATION_QUEUE
            );
            $queue->enqueue($flashMessage);
        } catch (\Exception $e) {
            // A failed toast must never break a save; the purge result itself is already logged.
            $this->logger?->warning('IgniterCF: Could not enqueue backend notification', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Check if notifications should be shown
     */
    private function shouldShowNotifications(): bool
    {
        // Always show notifications in backend context
        // Could be extended with a configuration option
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;

        return $request instanceof ServerRequestInterface
            && ApplicationType::fromRequest($request)->isBackend();
    }

    /**
     * Truncate message to max length
     */
    private function truncateMessage(string $message, int $maxLength): string
    {
        if (strlen($message) <= $maxLength) {
            return $message;
        }

        return substr($message, 0, $maxLength - 3) . '...';
    }
}

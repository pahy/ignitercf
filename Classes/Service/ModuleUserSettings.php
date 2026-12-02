<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Service;

/**
 * Per-user settings of the backend module, stored in the backend user's UC array
 */
class ModuleUserSettings
{
    public const UC_KEY = 'ignitercf';
    public const DEFAULT_DAYS = 7;
    public const AVAILABLE_DAYS = [7, 14, 30, 90];
    public const ALLOWED_SETTINGS = ['statisticsDays', 'chartDays'];

    /**
     * Number of days for a setting; invalid or missing values fall back to the default
     */
    public function getDays(string $key): int
    {
        $uc = $this->getBackendUser()->uc[self::UC_KEY] ?? [];
        $value = (int)($uc[$key] ?? self::DEFAULT_DAYS);

        return in_array($value, self::AVAILABLE_DAYS, true) ? $value : self::DEFAULT_DAYS;
    }

    /**
     * Store a days setting; unknown settings and unsupported values are ignored
     *
     * @return bool True if the value was stored
     */
    public function setDays(string $key, int $days): bool
    {
        if (!in_array($key, self::ALLOWED_SETTINGS, true) || !in_array($days, self::AVAILABLE_DAYS, true)) {
            return false;
        }

        $backendUser = $this->getBackendUser();
        $backendUser->uc[self::UC_KEY][$key] = $days;
        $backendUser->writeUC();

        return true;
    }

    protected function getBackendUser(): object
    {
        return $GLOBALS['BE_USER'];
    }
}

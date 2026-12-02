<?php

defined('TYPO3') || die();

(static function (): void {
    // Hook: DataHandler - Auto-Purge bei Content-Änderungen
    $GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass'][]
        = \Pahy\Ignitercf\Hook\DataHandlerHook::class;

    // Hook: DataHandler commands - delete, move, copy, undelete, localize
    $GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass'][]
        = \Pahy\Ignitercf\Hook\DataHandlerHook::class;

    // Hook: Clear Cache - Reagiert auf "Clear all caches"
    $GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['clearCachePostProc'][]
        = \Pahy\Ignitercf\Hook\ClearCacheHook::class . '->clearCachePostProc';
})();

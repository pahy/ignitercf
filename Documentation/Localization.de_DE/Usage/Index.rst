.. include:: /Includes.rst.txt

.. _usage:

=========
Verwendung
=========

.. _usage-automatic:

Automatisches Purging
=====================

Nach der Konfiguration purgt IgniterCF den Cloudflare-Cache automatisch wenn:

*  **Content gespeichert wird** - Seiten (pages) oder Inhalte (tt_content)
*  **"Clear all caches" verwendet wird** - Im Backend oder via CLI

Es ist keine weitere Aktion erforderlich.

.. _usage-manual-dropdown:

Manuelles Purging: Cache-Dropdown
=================================

Um alle Cloudflare-Zones manuell zu purgen:

1. Im TYPO3 Backend, klicke auf das Cache-Icon (Blitz-Symbol, oben rechts)
2. Wähle :guilabel:`Clear Cloudflare Cache (All Zones)`
3. Ein Bestätigungsdialog erscheint
4. Nach der Bestätigung werden alle konfigurierten Zones gepurgt

.. _usage-manual-contextmenu:

Manuelles Purging: Context-Menu
===============================

Um den Cache einer einzelnen Seite zu purgen:

1. Im Seitenbaum, Rechtsklick auf eine Seite
2. Wähle :guilabel:`Clear Cloudflare Cache`
3. Bestätige den Dialog

Alle Sprachversionen der Seite werden gepurgt.

.. _usage-cli-commands:

CLI Commands
============

IgniterCF bietet Console Commands für Cache-Purging über die Kommandozeile.

.. _usage-cli-purge-all:

Alle Zones purgen
-----------------

Purgt den gesamten Cloudflare-Cache für alle konfigurierten Zones:

.. code-block:: bash

   vendor/bin/typo3 ignitercf:purge:all

   # Mit DDEV:
   ddev typo3 ignitercf:purge:all

.. _usage-cli-purge-zone:

Spezifische Zone purgen
-----------------------

Purgt den Cache für eine spezifische Site/Zone:

.. code-block:: bash

   vendor/bin/typo3 ignitercf:purge:zone --site=main

   # Mit DDEV:
   ddev typo3 ignitercf:purge:zone --site=my-shop

.. _usage-cli-purge-page:

Spezifische Seite purgen
------------------------

Purgt den Cache für eine spezifische Seite:

.. code-block:: bash

   # Alle Sprachen:
   vendor/bin/typo3 ignitercf:purge:page --page=123

   # Spezifische Sprache:
   vendor/bin/typo3 ignitercf:purge:page --page=123 --language=1

   # Mit DDEV:
   ddev typo3 ignitercf:purge:page --page=123

.. _usage-scheduler-tasks:

Scheduler
=========

Alle Commands laufen im Scheduler: :guilabel:`System → Scheduler → Add task → Execute console commands`,
dann das Command wählen und die Optionen ausfüllen.

.. list-table::
   :header-rows: 1
   :widths: 30 20 50

   * - Command
     - Optionen
     - Zweck
   * - ``ignitercf:purge:all``
     - -
     - Alle konfigurierten Zones purgen
   * - ``ignitercf:purge:zone``
     - ``--site``
     - Zone einer Site purgen
   * - ``ignitercf:purge:page``
     - ``--page, --language``
     - Eine Seite purgen (Sprache -1/leer = alle)
   * - ``ignitercf:purge:scheduled``
     - ``--since``
     - Seiten purgen, deren Start-/Endzeit erreicht wurde (alle 5 Minuten)
   * - ``ignitercf:chart:generate``
     - ``--days``
     - Statistik für Dashboard/Modul vorberechnen
   * - ``ignitercf:test:connection``
     - ``site``
     - Token und Zone prüfen
   * - ``ignitercf:logs:purge``
     - -
     - Log-Einträge löschen, die älter als logRetentionDays sind

.. _usage-scheduler-upgrade:

Upgrade von 1.x
---------------

Version 2.0 entfernt die IgniterCF-Scheduler-Tasks und die E-Mail-Fehlerbenachrichtigung. Den Upgrade-Wizard
``ignitercfMigrateSchedulerTasks`` (:guilabel:`Admin Tools → Upgrade → Upgrade Wizard`) ausführen; Zeitplan,
Gruppe und Parameter bestehender Tasks bleiben erhalten.


.. _usage-testing:

Testen
======

Nach der Konfiguration empfehlen wir diese Tests:

**Test 1:** Bearbeite ein Content-Element und speichere. Prüfe die Logs auf "Cloudflare cache purged".

**Test 2:** Verwende "Clear all caches" im Backend. Alle Zones sollten gepurgt werden.

**Test 3:** Rechtsklick auf eine Seite → "Clear Cloudflare Cache". Nur diese Seite sollte gepurgt werden.

Logs prüfen:

.. code-block:: bash

   grep -i cloudflare var/log/typo3_*.log | tail -10

.. _usage-debugging:

Debugging
=========

Debug-Modus aktivieren für ausführliches Logging:

.. code-block:: php

   // config/system/additional.php
   $GLOBALS['TYPO3_CONF_VARS']['LOG']['Pahy']['Ignitercf']['writerConfiguration'] = [
       \TYPO3\CMS\Core\Log\LogLevel::DEBUG => [
           \TYPO3\CMS\Core\Log\Writer\FileWriter::class => [
               'logFileInfix' => 'ignitercf'
           ],
       ],
   ];

Logs werden in ``var/log/typo3_ignitercf_*.log`` geschrieben.

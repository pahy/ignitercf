<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Service;

/**
 * Decides which record changes make a purge of neighbouring pages or old URLs necessary
 */
final class ChangeRelevance
{
    /**
     * Page fields whose change alters the page's own URL or its visibility. The URL as it was
     * before the change has to be purged as well, because Cloudflare still holds it.
     */
    private const URL_OR_VISIBILITY_FIELDS = [
        'slug', 'hidden', 'deleted', 'starttime', 'endtime', 'fe_group', 'doktype', 'sys_language_uid', 'l10n_parent',
    ];

    /**
     * Page fields that show up in menus, lists, breadcrumbs and sitemaps of other pages
     */
    private const LISTING_FIELDS = [
        'title', 'nav_title', 'subtitle', 'slug', 'hidden', 'deleted', 'nav_hide', 'doktype', 'sorting',
        'starttime', 'endtime', 'fe_group', 'shortcut', 'shortcut_mode', 'target', 'url',
    ];

    /** DataHandler commands that move, remove or duplicate records */
    public const RELEVANT_COMMANDS = ['delete', 'move', 'copy', 'undelete', 'localize'];

    /**
     * @param array<string, mixed> $fieldArray Changed fields
     */
    public static function changesUrlOrVisibility(array $fieldArray): bool
    {
        return array_intersect_key($fieldArray, array_flip(self::URL_OR_VISIBILITY_FIELDS)) !== [];
    }

    /**
     * Whether the parent page (menus, page lists) is affected by saving a page record
     *
     * @param string $status 'new' or 'update'
     * @param array<string, mixed> $fieldArray Changed fields
     */
    public static function affectsParentListing(string $status, array $fieldArray): bool
    {
        if ($status === 'new') {
            return true;
        }

        return array_intersect_key($fieldArray, array_flip(self::LISTING_FIELDS)) !== [];
    }
}

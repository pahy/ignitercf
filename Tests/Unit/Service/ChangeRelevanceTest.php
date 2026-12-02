<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Tests\Unit\Service;

use Pahy\Ignitercf\Service\ChangeRelevance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ChangeRelevanceTest extends TestCase
{
    #[Test]
    #[DataProvider('urlOrVisibilityChanges')]
    public function detectsChangesThatInvalidateTheOldUrl(array $fields, bool $expected): void
    {
        self::assertSame($expected, ChangeRelevance::changesUrlOrVisibility($fields));
    }

    public static function urlOrVisibilityChanges(): array
    {
        return [
            'slug changed' => [['slug' => '/neu'], true],
            'page hidden' => [['hidden' => 1], true],
            'page deleted' => [['deleted' => 1], true],
            'publish date moved' => [['starttime' => 1893456000], true],
            'only the abstract' => [['abstract' => 'x'], false],
            'nothing' => [[], false],
        ];
    }

    #[Test]
    #[DataProvider('listingChanges')]
    public function detectsChangesThatShowUpInParentListings(string $status, array $fields, bool $expected): void
    {
        self::assertSame($expected, ChangeRelevance::affectsParentListing($status, $fields));
    }

    public static function listingChanges(): array
    {
        return [
            'new page always changes the menu' => ['new', ['title' => 'x'], true],
            'title changed' => ['update', ['title' => 'x'], true],
            'removed from navigation' => ['update', ['nav_hide' => 1], true],
            'reordered' => ['update', ['sorting' => 512], true],
            'seo description only' => ['update', ['description' => 'x'], false],
            'tstamp only' => ['update', ['tstamp' => 1], false],
        ];
    }
}

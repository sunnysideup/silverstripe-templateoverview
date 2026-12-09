<?php

declare(strict_types=1);

namespace Sunnysideup\TemplateOverview\Tests;

use InvalidArgumentException;
use DateTimeImmutable;
use ReflectionMethod;
use SilverStripe\Dev\SapphireTest;
use Sunnysideup\TemplateOverview\Api\ReviewInventory;
use Sunnysideup\TemplateOverview\Api\RecentCMSEditInventory;
use Sunnysideup\TemplateOverview\Tasks\ReviewInventoryTask;

class ReviewInventoryTest extends SapphireTest
{
    protected $usesDatabase = false;

    public function testBaseUrlValidation(): void
    {
        self::assertSame('https://example.org/base', ReviewInventory::validateBase('https://example.org/base/'));
        foreach (['javascript:alert(1)', '//example.org', 'https://user:secret@example.org',
            'https://example.org/?q=1', 'https://example.org/#section'] as $url) {
            try {
                ReviewInventory::validateBase($url);
                self::fail('Unsafe base URL was accepted');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testCalendarMonthCutoffClampsTheDay(): void
    {
        self::assertSame('2025-11-28 14:15:16', RecentCMSEditInventory::cutoff(new DateTimeImmutable('2026-02-28 14:15:16'))->format('Y-m-d H:i:s'));
        self::assertSame('2026-02-28 14:15:16', RecentCMSEditInventory::cutoff(new DateTimeImmutable('2026-05-31 14:15:16'))->format('Y-m-d H:i:s'));
    }

    public function testCsvEscapesFormulaCellsAndPreservesOrdinaryText(): void
    {
        $file = fopen('php://memory', 'w+');
        $writeRow = new ReflectionMethod(ReviewInventoryTask::class, 'writeRow');
        $writeRow->invoke(null, $file, ['=1+1', ' +SUM(1,2)', "\tcmd", '-12', 'normal, text', "line\nnext"]);
        rewind($file);
        $row = fgetcsv($file, escape: '');
        fclose($file);
        self::assertSame(["'=1+1", "' +SUM(1,2)", "'\tcmd", "'-12", 'normal, text', "line\nnext"], $row);
    }

    public function testChecklistRowSeparatesPreparationAndDropsLiveElementAnchor(): void
    {
        $inventory = new ReviewInventory();
        foreach (['siteBase' => 'https://test.example.org', 'liveBase' => 'https://live.example.org'] as $name => $value) {
            $property = new \ReflectionProperty(ReviewInventory::class, $name);
            $property->setValue($inventory, $value);
        }
        $row = new ReflectionMethod(ReviewInventory::class, 'row');
        $item = $row->invoke($inventory, 'element', 'Example', 'Page element', 'Example', 'Check it', '/page#e123', true);
        self::assertSame('Testing', $item['Section']);
        self::assertSame('https://test.example.org/page#e123', $item['Test link']);
        self::assertSame('https://live.example.org/page', $item['Live comparison (unverified)']);
        $unresolved = $row->invoke($inventory, 'element', 'Missing', 'Page element', 'Missing', 'Find one', '', false);
        self::assertSame('Prepare before testing', $unresolved['Section']);
        self::assertSame('Needs preparation', $unresolved['Status']);
    }
}

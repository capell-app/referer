<?php

declare(strict_types=1);

use Capell\Referer\Console\Commands\SeedRefererDemoCommand;
use Capell\Referer\Console\Commands\SeedRefererScreenshotFixtureCommand;
use Capell\Tests\Support\CapellManifest;
use Capell\Tests\Support\ScreenshotManifest;

it('declares the fixture command and a required marketplace report capture', function (): void {
    $manifestPath = __DIR__ . '/../../capell.json';
    $screenshotsPath = __DIR__ . '/../../docs/screenshots.json';
    $entry = ScreenshotManifest::entry($screenshotsPath, 'referer-admin-report');

    // Demo installs seed through their own command; the guarded screenshot fixture is only for captures.
    expect(CapellManifest::command($manifestPath, 'demo'))->toBe('capell:referer:demo')
        ->and(CapellManifest::consoleCommandNames($manifestPath))->toContain('capell:referer:demo')
        ->and(CapellManifest::consoleCommandClasses($manifestPath))->toContain(SeedRefererDemoCommand::class)
        ->and(CapellManifest::consoleCommandNames($manifestPath))->toContain('capell:referer:screenshot-fixture')
        ->and(CapellManifest::consoleCommandClasses($manifestPath))->toContain(SeedRefererScreenshotFixtureCommand::class)
        ->and(ScreenshotManifest::fixtureCommands($screenshotsPath))->toContain('capell:referer:screenshot-fixture')
        ->and($entry['required'] ?? null)->toBeTrue()
        ->and($entry['url'])->toBe('/referer')
        ->and($entry['waitFor'] ?? null)->toBe('table tbody tr:has-text("Google"):has-text("128")')
        ->and(data_get($entry, 'entryState.setup.command'))->toBe('capell:referer:screenshot-fixture')
        ->and(data_get($entry, 'entryState.setup.args'))->toBe(['--force'])
        // The capture recipe exists before a real image can be advertised in the Marketplace.
        ->and($entry['screenshotPath'] ?? null)->toBe('packages/referer/docs/screenshots/referer-admin-report.png');
});

it('tells buyers what is counted as the guide does: stored pages are, and AI assistants have a name', function (): void {
    $manifest = json_decode((string) file_get_contents(__DIR__ . '/../../capell.json'), true, flags: JSON_THROW_ON_ERROR);
    $answers = implode(' ', array_column((array) data_get($manifest, 'marketplace.faq', []), 'answer'));

    // The listing went on saying a page from HTML Cache's copy was skipped after such pages began to count.
    expect($answers)->not->toContain('saved copy')
        ->and($answers)->toContain('copy HTML Cache keeps is counted')
        ->and($answers)->toContain((string) trans('capell-referer::sources.ai_assistants', [], 'en'));
});

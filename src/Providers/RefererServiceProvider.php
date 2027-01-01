<?php

declare(strict_types=1);

namespace Capell\Referer\Providers;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\TableName;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\Referer\Actions\RefererHealthSignal;
use Capell\Referer\Console\Commands\PruneRefererCountsCommand;
use Capell\Referer\Console\Commands\SeedRefererDemoCommand;
use Capell\Referer\Console\Commands\SeedRefererScreenshotFixtureCommand;
use Capell\Referer\Http\Middleware\RecordRefererMiddleware;
use Capell\Referer\Models\RefererDailyCount;
use Capell\Referer\Models\RefererSourceTotal;
use Illuminate\Console\Scheduling\Schedule;
use Override;
use Spatie\LaravelPackageTools\Package;

final class RefererServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'capell-referer';

    public static string $packageName = 'capell-app/referer';

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile(self::$name)
            ->hasTranslations()
            ->hasViews(self::$name)
            ->hasCommand(PruneRefererCountsCommand::class)
            ->hasCommand(SeedRefererDemoCommand::class)
            ->hasCommand(SeedRefererScreenshotFixtureCommand::class)
            ->hasMigrations(['2026_09_14_000001_create_referer_counts_tables', '2026_12_30_000010_index_the_columns_referer_looks_up']);
    }

    #[Override]
    public function registeringPackage(): void
    {
        $this->app->register(ConsoleServiceProvider::class);

        parent::registeringPackage();

        $this->app->singleton(RefererHealthSignal::class);
        $this->app->register(AdminServiceProvider::class);
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        $this
            ->registerModels()
            ->registerProtectedTables()
            ->registerFrontendMiddleware()
            ->registerRetentionSchedule();

    }

    private function registerModels(): self
    {
        $models = [RefererDailyCount::class, RefererSourceTotal::class];

        $this->surface()->models($models);

        return $this;
    }

    private function registerProtectedTables(): self
    {
        CapellCore::registerProtectedTable(TableName::resolve('referer_daily_counts'));
        CapellCore::registerProtectedTable(TableName::resolve('referer_source_totals'));
        CapellCore::registerProtectedTable(TableName::resolve('referer_retention_state'));

        return $this;
    }

    private function registerFrontendMiddleware(): self
    {
        if (! class_exists(FrontendRouteMiddlewareRegistry::class)) {
            return $this;
        }

        // Outside `web`: a page cache answers from its stored copy just after it, and nothing further in runs then.
        $configure = static fn (FrontendRouteMiddlewareRegistry $registry): FrontendRouteMiddlewareRegistry => $registry->insertBefore(
            'web',
            [RecordRefererMiddleware::class],
        );

        $this->callAfterResolving(FrontendRouteMiddlewareRegistry::class, $configure);

        return $this;
    }

    private function registerRetentionSchedule(): self
    {
        $this->registerSchedule(static function (Schedule $schedule): void {
            $schedule->command('capell:referer:prune')
                ->daily()
                ->withoutOverlapping();
        });

        return $this;
    }
}

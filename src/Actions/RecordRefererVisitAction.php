<?php

declare(strict_types=1);

namespace Capell\Referer\Actions;

use Capell\Core\Actions\SiteDomains\ResolveSiteDomainAction;
use Capell\Core\Data\SiteDomains\SiteDomainResolutionData;
use Capell\Core\Data\SiteDomains\SiteRequestTargetData;
use Capell\Core\Models\Site;
use Capell\Frontend\Support\Loader\SiteLoader;
use Capell\Referer\Data\ReferralSourceData;
use Illuminate\Http\Request;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Counts one arrival from another site. A page served from a stored copy never loaded its site,
 * so the site is looked up here from the address.
 *
 * @method static void run(Request $request, ?Site $site)
 */
final class RecordRefererVisitAction
{
    use AsFake;
    use AsObject;

    public function handle(Request $request, ?Site $site): void
    {
        try {
            $site ??= $this->siteAt($request);

            if (! $site instanceof Site) {
                return;
            }

            $source = ResolveReferralSourceAction::run($request, $site);

            if ($source instanceof ReferralSourceData) {
                RecordRefererCountAction::run($site, $source);
            }
        } catch (Throwable) {
            // Referral measurement is strictly best-effort and cannot disturb what runs after a page.
        }
    }

    private function siteAt(Request $request): ?Site
    {
        $sites = SiteLoader::getSites();
        $resolved = ResolveSiteDomainAction::run(SiteRequestTargetData::fromUrl($request->fullUrl()), $sites);

        return $resolved instanceof SiteDomainResolutionData
            ? $sites->firstWhere('id', $resolved->siteDomainForRequest()->site_id)
            : null;
    }
}

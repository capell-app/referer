<?php

declare(strict_types=1);

namespace Capell\Referer\Http\Middleware;

use Capell\Core\Models\Site;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Support\Http\CrawlerDetector;
use Capell\Referer\Actions\RecordRefererVisitAction;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class RecordRefererMiddleware
{
    public function __construct(
        private readonly FrontendContextReader $frontendContext,
        private readonly CrawlerDetector $crawlers = new CrawlerDetector,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->shouldInspect($request)) {
            return $next($request);
        }

        $response = $next($request);
        $storedCopy = $response->headers->get('X-Frontend-Cache') === 'HIT';

        if (! $this->answersWithAPage($response, $storedCopy)) {
            return $response;
        }

        try {
            // Read now: this only looks at what the request already loaded, and is emptied before the next one.
            $site = $this->frontendContext->site();

            if ($this->frontendContext->isError() || (! $site instanceof Site && ! $storedCopy)) {
                return $response;
            }

            // Runs once the visitor has the page, so counting adds no query to the wait, stored copy or not.
            defer(static fn () => RecordRefererVisitAction::run($request, $site));
        } catch (Throwable) {
            // Referral measurement is strictly best-effort and cannot change page delivery.
        }

        return $response;
    }

    /** A browser that still holds a stored page gets a 304, which names no content type. */
    private function answersWithAPage(Response $response, bool $storedCopy): bool
    {
        return match ($response->getStatusCode()) {
            Response::HTTP_OK => str_contains(strtolower((string) $response->headers->get('Content-Type')), 'text/html'),
            Response::HTTP_NOT_MODIFIED => $storedCopy,
            default => false,
        };
    }

    private function shouldInspect(Request $request): bool
    {
        if (config('capell-referer.enabled', true) !== true || ! $request->isMethod('GET')) {
            return false;
        }

        if ((string) $request->headers->get('referer') === '') {
            return false;
        }

        if ($request->hasHeader('X-Livewire') || $request->hasHeader('X-Inertia')) {
            return false;
        }

        if ($this->isSpeculative($request) || $this->crawlers->isCrawler($request->userAgent())) {
            return false;
        }

        $path = trim($request->path(), '/');

        if ($request->query('preview') !== null
            || $request->routeIs('*preview*')
            || preg_match('#^(?:admin|api|livewire|health|healthz|up|status|metrics|preview|_debugbar)(?:/|$)#i', $path)) {
            return false;
        }

        return ! preg_match('#\.(?:css|js|map|json|xml|txt|ico|png|jpe?g|gif|svg|webp|avif|woff2?|ttf|otf|pdf|zip)$#i', $path);
    }

    /**
     * Prefetch and prerender fetches may never be shown to a person, so they are not arrivals.
     */
    private function isSpeculative(Request $request): bool
    {
        foreach (['Sec-Purpose', 'Purpose', 'X-Purpose', 'X-Moz'] as $header) {
            $value = strtolower((string) $request->headers->get($header));

            if (str_contains($value, 'prefetch') || str_contains($value, 'prerender') || str_contains($value, 'preview')) {
                return true;
            }
        }

        return false;
    }
}

<?php

declare(strict_types=1);

use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\Referer\Http\Middleware\RecordRefererMiddleware;

it('stands outside the point where a page cache answers from its stored copy', function (): void {
    $registry = resolve(FrontendRouteMiddlewareRegistry::class);
    // The place HTML Cache registers its own middleware.
    $registry->insertAfter('web', ['frontend.cache']);
    $middleware = $registry->all();

    $collectorPosition = array_search(RecordRefererMiddleware::class, $middleware, true);
    $cachePosition = array_search('frontend.cache', $middleware, true);

    if (! is_int($collectorPosition) || ! is_int($cachePosition)) {
        throw new LogicException('The frontend middleware registry is missing the expected entries.');
    }

    expect($collectorPosition)->toBeLessThan($cachePosition);
});

<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Referer\Http\Middleware\RecordRefererMiddleware;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    Schema::dropIfExists('referer_daily_counts');
    Schema::dropIfExists('referer_source_totals');
    Schema::dropIfExists('referer_retention_state');
    Schema::create('referer_daily_counts', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('site_id');
        $table->date('date');
        $table->string('source_key', 64);
        $table->unsignedBigInteger('count')->default(0);
        $table->unique(['site_id', 'date', 'source_key']);
    });
    Schema::create('referer_source_totals', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('site_id');
        $table->string('source_key', 64);
        $table->unsignedBigInteger('count')->default(0);
        $table->date('collection_started_on');
        $table->unique(['site_id', 'source_key']);
    });
});

/** Laravel runs deferred work once the answer has left; a test has to say when that is. */
function afterTheAnswerIsSent(): void
{
    resolve(DeferredCallbackCollection::class)->invoke();
}

/**
 * A page HTML Cache answers itself: nothing further in ran, so no site was loaded.
 *
 * @param  array<string, string>  $server
 */
function storedPageVisit(string $url, string $referer, int $status = Response::HTTP_OK, array $server = []): Response
{
    $context = Mockery::mock(FrontendContextReader::class);
    $context->shouldReceive('site')->andReturnNull();
    $context->shouldReceive('isError')->andReturnFalse();

    $request = Request::create($url, 'GET', [], [], [], [
        'HTTP_REFERER' => $referer,
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh) AppleWebKit/537.36 Chrome/130.0 Safari/537.36',
        ...$server,
    ]);

    return new RecordRefererMiddleware($context)->handle($request, static fn (): Response => new Response(
        $status === Response::HTTP_NOT_MODIFIED ? '' : '<html>stored</html>',
        $status,
        ['Content-Type' => 'text/html', 'X-Frontend-Cache' => 'HIT'],
    ));
}

it('counts a visit to a stored page, and asks the database nothing before the answer is sent', function (int $status): void {
    $domain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'www.example.com', 'path' => null]);
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'other.example.org', 'path' => null]);

    DB::enableQueryLog();
    $response = storedPageVisit('https://www.example.com/about', 'https://chatgpt.com/', $status);

    expect(DB::getQueryLog())->toBe([])
        ->and($response->getStatusCode())->toBe($status);

    afterTheAnswerIsSent();

    expect(DB::table('referer_daily_counts')->get(['site_id', 'source_key', 'count'])->map(fn (object $row): array => (array) $row)->all())
        ->toBe([['site_id' => $domain->site_id, 'source_key' => 'ai_assistants', 'count' => 1]]);
})->with([
    'sent in full' => [Response::HTTP_OK],
    'the browser still held it' => [Response::HTTP_NOT_MODIFIED],
]);

it('does not count a stored page for crawlers, prefetches, visits from the site itself or unknown addresses', function (string $url, string $referer, int $status, array $server): void {
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'www.example.com', 'path' => null]);

    storedPageVisit($url, $referer, $status, $server);
    afterTheAnswerIsSent();

    expect(DB::table('referer_daily_counts')->count())->toBe(0);
})->with([
    'crawler' => ['https://www.example.com/', 'https://chatgpt.com/', 200, ['HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1)']],
    'prefetch' => ['https://www.example.com/', 'https://chatgpt.com/', 200, ['HTTP_SEC_PURPOSE' => 'prefetch']],
    'from the site itself' => ['https://www.example.com/', 'https://www.example.com/news', 200, []],
    'no site at the address' => ['https://unknown.example.net/', 'https://chatgpt.com/', 200, []],
    'stored error page' => ['https://www.example.com/', 'https://chatgpt.com/', 404, []],
]);

it('records an external referrer after a successful HTML origin response without changing the response', function (): void {
    $site = new Site;
    $site->setAttribute('id', 12);

    $context = Mockery::mock(FrontendContextReader::class);
    $context->shouldReceive('site')->andReturn($site);
    $context->shouldReceive('isError')->andReturnFalse();

    $middleware = new RecordRefererMiddleware($context);
    $request = Request::create('/', 'GET', [], [], [], [
        'HTTP_HOST' => 'www.example.com',
        'HTTP_REFERER' => 'https://www.google.com/search?q=capell',
    ]);

    $response = $middleware->handle($request, static fn (): Response => new Response(
        '<html><body>OK</body></html>',
        Response::HTTP_OK,
        ['Content-Type' => 'text/html; charset=UTF-8'],
    ));

    expect(DB::table('referer_daily_counts')->count())->toBe(0);
    afterTheAnswerIsSent();

    expect($response->getStatusCode())->toBe(Response::HTTP_OK)
        ->and(DB::table('referer_daily_counts')->where('site_id', 12)->value('count'))->toBe(1);
});

it('does not collect assets, redirects, or non-HTML responses', function (): void {
    $context = Mockery::mock(FrontendContextReader::class);
    $context->shouldReceive('site')->andReturn((new Site)->forceFill(['id' => 12]));
    $context->shouldReceive('isError')->andReturnFalse();
    $middleware = new RecordRefererMiddleware($context);

    $asset = Request::create('/build/app.js', 'GET', [], [], [], ['HTTP_REFERER' => 'https://www.google.com']);
    $redirect = Request::create('/', 'GET', [], [], [], ['HTTP_REFERER' => 'https://www.google.com']);
    $json = Request::create('/', 'GET', [], [], [], ['HTTP_REFERER' => 'https://www.google.com']);

    $next = static fn (): Response => new Response('', Response::HTTP_FOUND, ['Location' => '/next']);
    $middleware->handle($asset, $next);
    $middleware->handle($redirect, $next);
    $middleware->handle($json, static fn (): Response => new Response('{}', Response::HTTP_OK, ['Content-Type' => 'application/json']));
    afterTheAnswerIsSent();

    expect(DB::table('referer_daily_counts')->count())->toBe(0);
});

it('does not count crawlers, prefetches or prerenders', function (array $server): void {
    $context = Mockery::mock(FrontendContextReader::class);
    $context->shouldReceive('site')->andReturn((new Site)->forceFill(['id' => 12]));
    $context->shouldReceive('isError')->andReturnFalse();
    $middleware = new RecordRefererMiddleware($context);

    $request = Request::create('/', 'GET', [], [], [], [
        'HTTP_HOST' => 'www.example.com',
        'HTTP_REFERER' => 'https://www.google.com/search?q=capell',
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh) AppleWebKit/537.36 Chrome/130.0 Safari/537.36',
        ...$server,
    ]);

    $middleware->handle($request, static fn (): Response => new Response('<html></html>', Response::HTTP_OK, ['Content-Type' => 'text/html']));
    afterTheAnswerIsSent();

    expect(DB::table('referer_daily_counts')->count())->toBe(0);
})->with([
    'search crawler' => [['HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']],
    'link preview' => [['HTTP_USER_AGENT' => 'facebookexternalhit/1.1']],
    'empty user agent' => [['HTTP_USER_AGENT' => '']],
    'sec-purpose prefetch' => [['HTTP_SEC_PURPOSE' => 'prefetch']],
    'sec-purpose prerender' => [['HTTP_SEC_PURPOSE' => 'prefetch;prerender']],
    'legacy purpose header' => [['HTTP_PURPOSE' => 'prefetch']],
]);

it('skips requests that are not public page views', function (string $method, string $uri, array $server, bool $enabled): void {
    config()->set('capell-referer.enabled', $enabled);
    $context = Mockery::mock(FrontendContextReader::class);
    $context->shouldReceive('site')->andReturn((new Site)->forceFill(['id' => 12]));
    $context->shouldReceive('isError')->andReturnFalse();
    $middleware = new RecordRefererMiddleware($context);

    $request = Request::create($uri, $method, [], [], [], [
        'HTTP_HOST' => 'www.example.com',
        'HTTP_REFERER' => 'https://www.google.com/search?q=capell',
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh) AppleWebKit/537.36 Chrome/130.0 Safari/537.36',
        ...$server,
    ]);

    $middleware->handle($request, static fn (): Response => new Response('<html></html>', Response::HTTP_OK, ['Content-Type' => 'text/html']));
    afterTheAnswerIsSent();

    expect(DB::table('referer_daily_counts')->count())->toBe(0);
})->with([
    'collection disabled' => ['GET', '/', [], false],
    'form submission' => ['POST', '/', [], true],
    'livewire update' => ['GET', '/', ['HTTP_X_LIVEWIRE' => 'true'], true],
    'inertia visit' => ['GET', '/', ['HTTP_X_INERTIA' => 'true'], true],
    'admin area' => ['GET', '/admin/pages', [], true],
    'preview query' => ['GET', '/?preview=1', [], true],
    'api path' => ['GET', '/api/pages', [], true],
]);

it('does not count error pages or requests without a resolved site', function (bool $hasSite, bool $isError): void {
    $site = new Site;
    $site->setAttribute('id', 12);

    $context = Mockery::mock(FrontendContextReader::class);
    $context->shouldReceive('site')->andReturn($hasSite ? $site : null);
    $context->shouldReceive('isError')->andReturn($isError);
    $middleware = new RecordRefererMiddleware($context);

    $request = Request::create('/', 'GET', [], [], [], [
        'HTTP_HOST' => 'www.example.com',
        'HTTP_REFERER' => 'https://www.google.com/search?q=capell',
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh) AppleWebKit/537.36 Chrome/130.0 Safari/537.36',
    ]);

    $response = $middleware->handle($request, static fn (): Response => new Response('<html>page</html>', Response::HTTP_OK, ['Content-Type' => 'text/html']));
    afterTheAnswerIsSent();

    expect($response->getContent())->toBe('<html>page</html>')
        ->and(DB::table('referer_daily_counts')->count())->toBe(0);
})->with([
    'no site' => [false, false],
    'error page' => [true, true],
]);

it('never lets a measurement failure change page delivery', function (): void {
    $context = Mockery::mock(FrontendContextReader::class);
    $context->shouldReceive('site')->andThrow(new RuntimeException('context unavailable'));
    $middleware = new RecordRefererMiddleware($context);

    $request = Request::create('/', 'GET', [], [], [], [
        'HTTP_HOST' => 'www.example.com',
        'HTTP_REFERER' => 'https://www.google.com/search?q=capell',
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh) AppleWebKit/537.36 Chrome/130.0 Safari/537.36',
    ]);

    $response = $middleware->handle($request, static fn (): Response => new Response('<html>page</html>', Response::HTTP_OK, ['Content-Type' => 'text/html']));
    afterTheAnswerIsSent();

    expect($response->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($response->getContent())->toBe('<html>page</html>');
});

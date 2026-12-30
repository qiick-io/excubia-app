<?php

declare(strict_types=1);

use Qiick\Excubia\Laravel\LaravelReportService;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The system project checks this install's own code (#222): every key `config/*.php` reads is
 * listed in `.env.example`, and nothing listed there is unread, so a fresh install's first report
 * has no `env-example-sync` findings a self-hoster cannot act on. Runs excubia-core's own check
 * on the app, as RunSystemReportAction does; it reads key names only, never `.env`.
 */
it('keeps .env.example in sync with the keys config/*.php reads', function () {
    $report = (new LaravelReportService(
        new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 503])),
    ))->report(app());
    $check = collect($report->payload['checks'])->firstWhere('checkId', 'env-example-sync');

    expect($check['findings'] ?? null)->toBe([])
        ->and($check['status'] ?? null)->toBe('pass');
});

<?php

declare(strict_types=1);

namespace Tests\Support;

use ReflectionProperty;

/**
 * Runs feature requests with the web authorisation rules while fixture setup and Artisan
 * commands still run as CLI. Default requests model a same-origin browser.
 */
trait UsesHttpRuntimeTrait
{
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $consoleMode = new ReflectionProperty($this->app, 'isRunningInConsole');
        $wasRunningInConsole = $this->app->runningInConsole();

        // Laravel skips CSRF for CLI tests. In HTTP mode it accepts same-origin requests.
        // An explicit Fetch Metadata header or a non-testing environment can exercise CSRF.
        if ($wasRunningInConsole && $this->app->runningUnitTests()) {
            $server += ['HTTP_SEC_FETCH_SITE' => $this->serverVariables['HTTP_SEC_FETCH_SITE'] ?? 'same-origin'];
        }

        $consoleMode->setValue($this->app, false);

        try {
            $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
            $confirmation = $this->confirmChallengedRequest($response, $server, $cookies);
            if ($confirmation !== null) {
                [$server, $cookies] = $confirmation;

                return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
            }

            return $response;
        } finally {
            $consoleMode->setValue($this->app, $wasRunningInConsole);
        }
    }
}

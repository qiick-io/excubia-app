<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use Tests\Support\ConfirmsOrdinarySensitiveRequestsTrait;
use Tests\Support\UsesHttpRuntimeTrait;

/**
 * Keeps Laravel feature requests in the HTTP runtime while allowing console test fixtures.
 */
abstract class TestCase extends BaseTestCase
{
    use ConfirmsOrdinarySensitiveRequestsTrait, UsesHttpRuntimeTrait;

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}

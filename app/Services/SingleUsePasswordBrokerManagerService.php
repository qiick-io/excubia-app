<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Auth\AuthManager;
use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Auth\Passwords\PasswordBrokerManager;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use InvalidArgumentException;
use LogicException;

/**
 * Keeps Laravel's token issuance and configuration while replacing redemption.
 */
final class SingleUsePasswordBrokerManagerService extends PasswordBrokerManager
{
    protected function resolve($name): SingleUsePasswordBrokerService
    {
        $config = $this->getConfig($name);

        if ($config === null) {
            throw new InvalidArgumentException("Password resetter [{$name}] is not defined.");
        }

        $repository = $this->createTokenRepository($config);
        $users = $this->app->make(AuthManager::class)->createUserProvider($config['provider'] ?? null);

        if (! $repository instanceof DatabaseTokenRepository || $users === null) {
            throw new LogicException('Password reset requires database token storage and a user provider.');
        }

        return new SingleUsePasswordBrokerService(
            $repository,
            $users,
            $this->app->make(Dispatcher::class),
            $this->app->make(ConfigRepository::class)->get('auth.timebox_duration', 200000),
            $config['table'],
            $config['expire'] ?? 60,
        );
    }
}

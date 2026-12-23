<?php

declare(strict_types=1);

use App\Models\Project;
use App\Models\UserGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\RedirectController;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Reflector;
use Illuminate\Support\Str;

it('constrains application route parameters used as record IDs', function (): void {
    $identifierPatterns = (new RoutingRoute('GET', '{number}/{uuid}', []))
        ->whereNumber('number')
        ->whereUuid('uuid')
        ->wheres;
    $unconstrained = [];
    $untypedIdentifiers = ['conversation', 'group'];

    foreach (Route::getRoutes() as $route) {
        $controller = ltrim($route->getControllerClass() ?? '', '\\');
        $isPasskeyDeletion = $route->getName() === 'passkey.destroy';
        if ($controller !== '' && $controller !== RedirectController::class
            && ! str_starts_with($controller, 'App\\') && ! $isPasskeyDeletion) {
            continue;
        }

        $identifierParameters = [];
        foreach ($route->signatureParameters(['subClass' => Model::class]) as $argument) {
            $parameter = $argument->getName();
            if (! in_array($parameter, $route->parameterNames(), true)) {
                $parameter = Str::snake($parameter);
            }

            $modelClass = Reflector::getParameterClassName($argument);
            if ($modelClass === null) {
                continue;
            }

            $field = $route->bindingFieldFor($parameter) ?? (new $modelClass)->getRouteKeyName();
            if (in_array($field, ['id', 'public_id', 'uuid', 'subject'], true)) {
                $identifierParameters[$parameter] = $modelClass;
            }
        }

        foreach ($route->parameterNames() as $parameter) {
            if (! isset($identifierParameters[$parameter]) && ! in_array($parameter, $untypedIdentifiers, true)
                && preg_match('/^(?:id|uuid)$|(?:_id|_uuid|Id|Uuid)$/', $parameter) !== 1) {
                continue;
            }

            $modelClass = $identifierParameters[$parameter] ?? null;
            // Project writes share a URI with slug reads. The binder preserves a 404 for
            // invalid UUIDs. The group binder accepts both legacy numeric IDs and UUIDs.
            if (in_array($modelClass, [Project::class, UserGroup::class], true)
                && (new ReflectionMethod($modelClass, 'resolveRouteBinding'))->getDeclaringClass()->getName() === $modelClass) {
                continue;
            }

            if (in_array($route->wheres[$parameter] ?? null, $identifierPatterns, true)
                || (! $isPasskeyDeletion && Route::getBindingCallback($parameter) !== null)) {
                continue;
            }

            $unconstrained[] = sprintf('%s %s [%s]', $route->methods()[0], $route->uri(), $parameter);
        }
    }

    expect($unconstrained)->toBe([]);
});

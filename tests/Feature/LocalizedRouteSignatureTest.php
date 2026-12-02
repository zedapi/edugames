<?php

use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

function routeBoundParameters(ReflectionFunctionAbstract $method): array
{
    return array_values(array_filter($method->getParameters(), function (ReflectionParameter $parameter): bool {
        $type = $parameter->getType();

        if (! $type instanceof ReflectionNamedType) {
            return true;
        }

        if ($type->isBuiltin()) {
            return in_array($type->getName(), ['string', 'int', 'float', 'bool', 'mixed'], true);
        }

        $name = $type->getName();

        return is_a($name, UrlRoutable::class, true) || is_a($name, BackedEnum::class, true);
    }));
}

function localizedRouteHandler(RoutingRoute $route): ?ReflectionFunctionAbstract
{
    $action = $route->getActionName();

    if ($action === 'Closure') {
        return null;
    }

    [$class, $method] = str_contains($action, '@')
        ? explode('@', $action, 2)
        : [$action, '__invoke'];

    if (! class_exists($class) || ! method_exists($class, $method)) {
        return null;
    }

    return new ReflectionMethod($class, $method);
}

it('takes string $locale before any bound parameter on every localized route', function (): void {
    $violations = [];

    foreach (Route::getRoutes() as $route) {
        if (($route->parameterNames()[0] ?? null) !== 'locale') {
            continue;
        }

        $handler = localizedRouteHandler($route);

        if (! $handler instanceof ReflectionFunctionAbstract) {
            continue;
        }

        $bound = routeBoundParameters($handler);

        if ($bound === []) {
            continue;
        }

        $type = $bound[0]->getType();

        if ($bound[0]->getName() === 'locale' && $type instanceof ReflectionNamedType && $type->getName() === 'string') {
            continue;
        }

        $violations[] = sprintf(
            '%s [%s] receives $%s first; the {locale} prefix binds the locale there',
            $route->uri(),
            $route->getActionName(),
            $bound[0]->getName(),
        );
    }

    expect($violations)->toBe([]);
});

<?php

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;

/*
| Spec 04 acceptance 15, test 14 (11-security-hardening §11.4): pagination is mandatory on
| every list route. A list route declares itself with ->defaults('lists', true); this test
| then checks that its controller method paginates, and that no GET `*.index` route can
| skip the declaration.
*/

function listRoutes(): array
{
    return array_values(array_filter(
        Route::getRoutes()->getRoutes(),
        fn (LaravelRoute $r) => ($r->defaults['lists'] ?? false) === true,
    ));
}

it('has at least the back-office lists registered', function () {
    $names = array_map(fn (LaravelRoute $r) => $r->getName(), listRoutes());

    expect($names)->toContain('admin.managers.index')->toContain('admin.audit-logs.index');
});

it('requires every GET *.index route to declare itself a list', function () {
    $undeclared = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $name = (string) $route->getName();
        if (in_array('GET', $route->methods(), true) && str_ends_with($name, '.index') && ! ($route->defaults['lists'] ?? false)) {
            $undeclared[] = $name;
        }
    }

    expect($undeclared)->toBe([]);
});

it('paginates in every declared list route (the controller or its service calls paginate)', function () {
    $offenders = [];

    foreach (listRoutes() as $route) {
        $action = $route->getActionName();
        [$class, $method] = array_pad(explode('@', $action), 2, '__invoke');
        $source = (new ReflectionMethod($class, $method))->getFileName();
        $body = implode('', array_slice(
            file($source),
            (new ReflectionMethod($class, $method))->getStartLine() - 1,
            (new ReflectionMethod($class, $method))->getEndLine() - (new ReflectionMethod($class, $method))->getStartLine() + 1,
        ));

        if (! str_contains($body, 'paginate(') && ! str_contains($body, 'pageSize()')) {
            $offenders[] = $route->getName();
        }
    }

    expect($offenders)->toBe([]);
});

it('exposes the out-of-band admin reset only as a CLI command, never a route (admin surface invariant)', function () {
    foreach (Route::getRoutes()->getRoutes() as $route) {
        // The storefront has its own customer reset (/auth/reset-password, spec 08); only the back office must have none.
        if (! str_starts_with($route->uri(), 'admin')) {
            continue;
        }
        expect(strtolower($route->uri().' '.$route->getActionName()))->not->toContain('reset-password');
    }
});

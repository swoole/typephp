--TEST--
URL actions bind the current controller and method on every dynamic route dispatch
--FILE--
<?php

class RouteController
{
    public function __construct(public string $id) {}

    public function view(): string { return $this->id . ':view'; }
    public function edit(): string { return $this->id . ':edit'; }
    public function save(): string { return $this->id . ':save'; }
    public function show(): string { return $this->id . ':show'; }
    private function internal(): string { return 'private'; }
}

class AdminRouteController extends RouteController
{
    public function view(): string { return $this->id . ':override'; }
    public function __call(string $name, array $args): string
    {
        return $this->id . ':magic:' . rawurlencode($name);
    }
}

function routeAction(string $url): mixed
{
    $params = [];
    parse_str(parse_url($url, PHP_URL_QUERY), $params);
    return $params['action'];
}

function dispatchRoute(object $controller, string $url): string
{
    $method = routeAction($url);
    return $controller->{$method}();
}

class ActionRouter
{
    public function dispatchAll(array $routes): array
    {
        $results = [];
        foreach ($routes as [$controller, $url]) {
            $method = routeAction($url);
            try {
                $results[] = $controller->{$method}();
            } catch (Error $e) {
                $results[] = 'error';
            }
        }
        return $results;
    }
}

function main(): void
{
    $a = new RouteController('a');
    $b = new RouteController('b');
    $admin = new AdminRouteController('admin');
    $routes = [
        [$a, '/?action=view'],
        [$a, '/?action=edit'],
        [$b, '/?action=v%69ew'],
        [$admin, '/?action=view'],
        [$b, '/?action=edit'],
        [$a, '/?action=save'],
        [$a, '/?action=show'],
        [$a, '/?action=view'],
        [$b, '/?action=VIEW'],
        [$a, '/?action=internal'],
        [$admin, '/?action=internal'],
        [$admin, '/?action=RouteController%3A%3Aview'],
        [$admin, '/?action=view%00edit'],
        [$a, '/?action=missing'],
        [$a, '/?action[]=view'],
        [$b, '/?action=view'],
        [$admin, '/?action=view'],
        [$a, '/?action=edit'],
    ];
    $results = [];
    foreach ($routes as [$controller, $url]) {
        try {
            $results[] = dispatchRoute($controller, $url);
        } catch (Error $e) {
            $results[] = 'error';
        }
    }
    echo implode("\n", $results), "\n";
    $router = new ActionRouter();
    var_dump($router->dispatchAll($routes) === $results);
}
?>
--EXPECT--
a:view
a:edit
b:view
admin:override
b:edit
a:save
a:show
a:view
b:view
error
admin:magic:internal
admin:magic:RouteController%3A%3Aview
admin:magic:view
error
error
b:view
admin:override
a:edit
bool(true)

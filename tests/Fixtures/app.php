<?php

// Usage: php app.php <method> <uri>. Prints the response body, a new line and the status code.

use AOWD\Attributes\GET;
use AOWD\Attributes\POST;
use AOWD\Router;

require dirname(__DIR__, 2) . "/vendor/autoload.php";

$_SERVER["REQUEST_METHOD"] = $argv[1];
$_SERVER["REQUEST_URI"] = $argv[2];

register_shutdown_function(function () {
    echo "\n" . http_response_code();
});

class fixtureRoutes
{
    #[GET('/both')]
    #[POST('/both')]
    public function both(): void
    {
        echo "both";
    }

    #[GET('/private')]
    private function hidden(): void
    {
        echo "private";
    }
}

$id = function (Router $router) {
    echo "id=" . $router->URLAttribute("id");
};

$router = new Router();
$router->registerRouteController(new fixtureRoutes());
$router->get("/", fn() => print("home"));
$router->get("/admin", fn() => print("admin"));
$router->get("/users/{id}", $id);
$router->get("/users/{id}/admin", fn() => print("user admin"));
$router->delete("/users/{userId}", fn(Router $router) => print("userId=" . $router->URLAttribute("userId")));
$router->get("/group/(a|b)/{id}", $id);
$router->get("/hyphen/{user-id}", fn(Router $router) => print($router->URLAttribute("user-id")));
$router->get("/file/{name}.{ext}", fn(Router $router) => print($router->URLAttribute("name") . " " . $router->URLAttribute("ext")));
$router->get("/one|/two", fn() => print("alternative"));
$router->get("/three/|/four/", fn() => print("slashed alternative"));
$router->get("^/anchored$", fn() => print("anchored"));
$router->get("/optional/[0-9]*", fn() => print("optional"));
$router->get("/tilde~/[a-z]+", fn() => print("tilde"));
$router->run();

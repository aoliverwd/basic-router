<?php

use AOWD\Attributes\GET;
use AOWD\Attributes\Middleware;
use AOWD\Router;

class middlewareWithoutInterface
{
    public function handle(): void
    {
    }
}

class controllerWithMissingMiddleware
{
    #[GET('/secret')]
    #[Middleware('App\Missing')]
    public function secret(): void
    {
    }
}

/** Run the fixture app in its own process, as the router exits after a request */
function fixtureCall(string $method, string $uri): string
{
    return (string) shell_exec(implode(" ", array_map("escapeshellarg", [
        PHP_BINARY,
        dirname(__DIR__) . "/Fixtures/app.php",
        $method,
        $uri,
    ])));
}

function routerFor(string $uri): Router
{
    $previous = $_SERVER["REQUEST_URI"] ?? null;
    $_SERVER["REQUEST_URI"] = $uri;
    $router = new Router();
    $_SERVER["REQUEST_URI"] = $previous;
    return $router;
}

test("Invalid middleware is rejected", function (string $middleware) {
    expect(fn() => (new Router())->get("/secret", fn() => "", [$middleware]))
        ->toThrow(InvalidArgumentException::class);
})->with(["App\Missing", middlewareWithoutInterface::class]);

test("Invalid middleware attribute is rejected", function () {
    expect(fn() => (new Router())->registerRouteController(new controllerWithMissingMiddleware()))
        ->toThrow(InvalidArgumentException::class);
});

test("Route matching", function (string $method, string $uri, string $expected) {
    expect(fixtureCall($method, $uri))->toBe($expected);
})->with([
    "root" => ["GET", "/", "home\n200"],
    "attribute" => ["GET", "/users/1", "id=1\n200"],
    "attribute name is specific to the method" => ["DELETE", "/users/1", "userId=1\n200"],
    "attribute does not span segments" => ["GET", "/users/1/admin", "user admin\n200"],
    "attribute does not match extra segments" => ["GET", "/users/1/2/3", "\n404"],
    "attribute is not empty" => ["GET", "/users//", "\n404"],
    "attribute after a regex group" => ["GET", "/group/a/7", "id=7\n200"],
    "attribute with a hyphen" => ["GET", "/hyphen/7", "7\n200"],
    "attributes in one segment" => ["GET", "/file/a.tar.gz", "a tar.gz\n200"],
    "first alternative" => ["GET", "/one", "alternative\n200"],
    "last alternative" => ["GET", "/two", "alternative\n200"],
    "alternative with a prefix" => ["GET", "/foo/two", "\n404"],
    "alternative with a suffix" => ["GET", "/one/foo", "\n404"],
    "first slashed alternative" => ["GET", "/three", "slashed alternative\n200"],
    "last slashed alternative" => ["GET", "/four", "slashed alternative\n200"],
    "explicit anchors" => ["GET", "/anchored", "anchored\n200"],
    "optional segment" => ["GET", "/optional/1", "optional\n200"],
    "missing optional segment" => ["GET", "/optional", "\n404"],
    "tilde" => ["GET", "/tilde~/a", "tilde\n200"],
    "double slash is not a host" => ["GET", "//example.com/admin", "\n404"],
    "absolute URI" => ["GET", "http://example.com/admin", "admin\n200"],
    "GET of multiple attributes" => ["GET", "/both", "both\n200"],
    "POST of multiple attributes" => ["POST", "/both", "both\n200"],
    "private method" => ["GET", "/private", "\n404"],
    "supported method without routes" => ["PUT", "/", "\n404"],
    "unsupported method" => ["PATCH", "//foo", "\n501"],
]);

test("Segment of zero is kept", function () {
    $router = routerFor("/segment/0/abc");
    expect($router->getSegment(1))->toBe("0");
    expect($router->getSegment(2))->toBe("abc");
});

test("Request path is not treated as a route", function () {
    expect(routerFor("/users/{id}")->getSegment(1))->toBe("{id}");
});

test("Query string is parsed", function () {
    expect(routerFor("/foo?q=a?b&r=//c")->getParameter("q"))->toBe("a?b");
    expect(routerFor("/foo?q=a?b&r=//c")->getParameter("r"))->toBe("//c");
});

test("Method is case insensitive when checking and unregistering", function () {
    $router = new Router();
    $router->get("/foo/{id}", fn() => "");
    expect($router->checkRoute("GET", "/foo/{id}"))->toBeCallable();
    expect($router->unregister("GET", "/foo/{id}"))->toBeTrue();
    expect($router->checkRoute("get", "/foo/{id}"))->toBeFalse();
});

test("Duplicate routes are reported", function () {
    $router = new Router();
    expect($router->get("/foo/{id}", fn() => ""))->toBeTrue();
    expect($router->get("/foo/{other}", fn() => ""))->toBeFalse();
});

test("Example query string is escaped", function () {
    $response = cURLCall("get", "/querystring?foo=%3Cscript%3E");
    expect($response["response"])->toBe("&lt;script&gt;");
});

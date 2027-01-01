<?php

namespace AOWD;

use AOWD\Interfaces\Middleware as MiddlewareInterface;
use AOWD\Interfaces\Route as RouteInterface;
use AOWD\Attributes\Middleware;
use AOWD\Attributes\Route;
use AOWD\Attributes\DELETE;
use AOWD\Attributes\POST;
use AOWD\Attributes\GET;
use AOWD\Attributes\PUT;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionAttribute;

final class Router
{
    private const string URL_ATTRIBUTE = '/\{([a-zA-Z-_]+)\}/';

    /**
     * Registered routes, keyed by lowercase HTTP method and then by route
     * @var array<string, array<string, array{
     *     handler: callable|array<mixed>,
     *     middleware: array<class-string<MiddlewareInterface>>,
     *     pattern: string,
     *     attributes: array<string, string>
     * }>>
     */
    private array $methods;

    /** @var mixed */
    private mixed $error_page;

    /** @var array<mixed> $path */
    public array|false $path;

    /** @var array<string, string|int> $url_attribute_data */
    private array $url_attribute_data = [];

    /**
     * Class constructor
     */
    public function __construct()
    {
        $this->methods = array_fill_keys(["get", "put", "post", "delete"], []);
        $this->error_page = null;
        $this->path = !empty($_SERVER["REQUEST_URI"])
            ? $this->parseRequestUri($_SERVER["REQUEST_URI"])
            : false;

        // Sanitize path
        if (isset($this->path["path"])) {
            $this->path["path"] = $this->appendSlash(htmlentities($this->path["path"], ENT_QUOTES, 'UTF-8'));
        }

        // Sanitize query parameters
        if (isset($this->path["query"])) {
            parse_str($this->path["query"], $this->path["query"]);
            $this->path["query"] = array_map(function ($value) {
                return is_scalar($value) ? htmlentities($value, ENT_QUOTES, 'UTF-8') : "";
            }, $this->path["query"]);
        }
    }

    /**
     * Split a request URI into its path and query
     * @return array<mixed>|false
     */
    private function parseRequestUri(string $uri): array|false
    {
        // Absolute-form request target I.E http://example.com/path
        if ($uri[0] !== "/") {
            return parse_url($uri);
        }

        // parse_url would read the first segment of "//foo/bar" as a host name
        $parts = explode("?", explode("#", $uri, 2)[0], 2);
        $path = ["path" => $parts[0]];

        if (isset($parts[1])) {
            $path["query"] = $parts[1];
        }

        return $path;
    }

    /**
     * Register a controller and its route attributes. Only public methods are registered.
     * @param  object $controllers
     * @return bool false if any of the routes already existed and were not registered
     */
    public function registerRouteController(...$controllers): bool
    {
        $registered = true;

        foreach ($controllers as $controller) {
            if (class_exists($controller::class)) {
                $refClass = new ReflectionClass($controller);

                $prepend_path = $controller instanceof RouteInterface
                    ? $controller->prepend_path
                    : "";

                foreach ($refClass->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                    foreach ($this->reflectionClassAttributes($method) as $attr) {
                        if ($attr instanceof ReflectionAttribute) {
                            $routeAttr = $attr->newInstance();
                            $path = $prepend_path . ($routeAttr->path ?? "");
                            $httpMethod = strtoupper($routeAttr->method ?? "");
                            $method_name = $method->getName();

                            // Collect middleware for this method
                            $middlewareList = [];
                            foreach ($method->getAttributes(Middleware::class) as $mwAttr) {
                                $middlewareList[] = $mwAttr->newInstance()->className;
                            }

                            if (!empty($method_name)) {
                                // Now register the route and attach middleware metadata
                                $registered = $this->register($httpMethod, $path, [$controller, $method_name], $middlewareList) && $registered;
                            }
                        }
                    }
                }
            }
        }

        return $registered;
    }

    /**
     * Return class attributes from reflection method
     * @param  ReflectionMethod $method
     * @return array<int, ReflectionAttribute<DELETE|GET|POST|PUT|Route>>|array<null>
     */
    private function reflectionClassAttributes(ReflectionMethod $method): array
    {
        $attribute_classes = [
            Route::class,
            GET::class,
            PUT::class,
            POST::class,
            DELETE::class,
        ];

        return array_merge(...array_map(fn ($class) => $method->getAttributes($class), $attribute_classes));
    }

    /**
     * Register new route
     * @param  string $method http method
     * @param  callable|array<mixed> $callback
     * @param  array<mixed> $middleware
     * @throws InvalidArgumentException if a middleware class is missing or does not implement the middleware interface
     */
    public function register(string $method, string $route, callable|array $callback, array $middleware = []): bool
    {
        $method = strtolower($method);
        $middleware = $this->validateMiddleware($middleware, $route);

        if (!$this->checkRoute($method, $route)) {
            $this->methods[$method][$this->formatRoute($route)] = [
                'handler' => $callback,
                'middleware' => $middleware,
                ...$this->compileRoute($route)
            ];
            return true;
        }

        return false;
    }

    /**
     * Ensure middleware can be executed, so that a route is never served without it
     * @param  array<mixed> $middleware
     * @return array<class-string<MiddlewareInterface>>
     */
    private function validateMiddleware(array $middleware, string $route): array
    {
        $valid = [];

        foreach ($middleware as $class) {
            if (!is_string($class) || !is_subclass_of($class, MiddlewareInterface::class)) {
                throw new InvalidArgumentException(sprintf(
                    'Middleware "%s" on route "%s" must be an existing class that implements %s',
                    is_string($class) ? $class : get_debug_type($class),
                    $route,
                    MiddlewareInterface::class
                ));
            }

            $valid[] = $class;
        }

        return $valid;
    }

    /**
     * Register get request helper method
     * @param  callable|array<mixed> $callback
     * @param  array<mixed> $middleware
     */
    public function get(string $route, callable|array $callback, array $middleware = []): bool
    {
        return $this->register('get', $route, $callback, $middleware);
    }

    /**
     * Register get request helper method
     * @param  callable|array<mixed> $callback
     * @param  array<mixed> $middleware
     */
    public function put(string $route, callable|array $callback, array $middleware = []): bool
    {
        return $this->register('put', $route, $callback, $middleware);
    }

    /**
     * Register get request helper method
     * @param  callable|array<mixed> $callback
     * @param  array<mixed> $middleware
     */
    public function post(string $route, callable|array $callback, array $middleware = []): bool
    {
        return $this->register('post', $route, $callback, $middleware);
    }

    /**
     * Register get request helper method
     * @param  callable|array<mixed> $callback
     * @param  array<mixed> $middleware
     */
    public function delete(string $route, callable|array $callback, array $middleware = []): bool
    {
        return $this->register('delete', $route, $callback, $middleware);
    }

    /**
     * Unregister route
     */
    public function unregister(string $method, string $route): bool
    {
        $method = strtolower($method);

        if ($this->checkRoute($method, $route)) {
            unset($this->methods[$method][$this->formatRoute($route)]);
            return true;
        }

        return false;
    }

    /**
     * Register 404 callback
     */
    public function register404(callable $callback): void
    {
        $this->error_page = $callback;
    }

    /**
     * Check route exists in method
     */
    public function checkRoute(string $method, string $route): callable|bool
    {
        $method = strtolower($method);
        $route = $this->formatRoute($route);

        return isset($this->methods[$method][$route]['handler'])
            && is_callable($this->methods[$method][$route]['handler'])
            ? $this->methods[$method][$route]['handler']
            : false;
    }

    /**
     * Run methods
     */
    public function run(): void
    {
        $route = $this->path["path"] ?? "";
        $method = strtolower($_SERVER["REQUEST_METHOD"]);
        $callback = "";

        // Method is not supported
        if (!isset($this->methods[$method])) {
            http_response_code(501);
            exit();
        }

        foreach ($this->methods[$method] as $method_callback) {
            if (preg_match($method_callback['pattern'], $route, $matches)) {
                $this->url_attribute_data = array_map(
                    fn ($group) => $matches[$group] ?? "",
                    $method_callback['attributes']
                );

                $callback = $method_callback;
                break;
            }
        }

        // Check if $callback is array
        if (is_array($callback)) {
            $handler = $callback['handler'];

            if (!is_callable($handler)) {
                throw new LogicException(sprintf('Handler for "%s %s" is not callable', strtoupper($method), $route));
            }

            // Execute middleware
            foreach ($callback['middleware'] as $mwClass) {
                new $mwClass()->handle();
            }

            // Run route handler
            http_response_code(200);
            $handler($this);
            exit();
        }

        $this->load404();
    }

    /**
     * Get segment from route
     */
    public function getSegment(int|string $segmentIdentifier): string|int
    {
        // Identifer id is a URL attribute
        if (is_string($segmentIdentifier)) {
            return $this->URLAttribute($segmentIdentifier);
        }

        $segments = is_array($this->path) && isset($this->path["path"]) ? explode("/", $this->path["path"]) : [];

        if (empty($segments)) {
            return "";
        }

        $segments = array_values(array_filter($segments, fn ($segment) => $segment !== ""));

        if ($segmentIdentifier < 0) {
            return $segments[count($segments) - abs($segmentIdentifier)] ?? "";
        }

        return isset($segments[$segmentIdentifier]) ? $segments[$segmentIdentifier] : "";
    }

    /**
     * Append a trailing slash, unless the path is empty or a single character
     */
    private function appendSlash(string $path): string
    {
        return $path . (strlen($path) > 1 && substr($path, -1) !== "/" ? "/" : "");
    }

    /**
     * Normalise a route, so equivalent routes I.E /users/{id} and /users/{userId}/ are stored once
     */
    private function formatRoute(string $route): string
    {
        // Routes are always anchored, an unescaped trailing $ is redundant
        $route = preg_replace('/(?<!\\\\)\$$/D', '', $route) ?? $route;

        return $this->appendSlash(
            preg_replace(self::URL_ATTRIBUTE, '([^/]+?)', $route) ?? $route
        );
    }

    /**
     * Compile a route to a regular expression, mapping URL attributes
     * I.E /users/{userId}/orders/{orderId} to named groups
     * @return array{pattern: string, attributes: array<string, string>}
     */
    private function compileRoute(string $route): array
    {
        $attributes = [];

        // Attribute names can contain hyphens, which are not valid in group names
        $route = preg_replace_callback(self::URL_ATTRIBUTE, function ($match) use (&$attributes) {
            $group = "_attribute" . count($attributes);
            $attributes[$group] = $match[1];
            return "(?<$group>[^/]+?)";
        }, $route) ?? $route;

        $route = $this->formatRoute($route);
        $end = "";

        // The trailing slash applies to every alternative in routes I.E /foo|/bar
        if (strlen($route) > 1 && str_ends_with($route, "/")) {
            $route = substr($route, 0, -1);
            $end = str_contains($route, "/|") ? "(?:/|(?<=/))" : "/";
        }

        // A control character delimiter never needs escaping within a route
        return [
            'pattern' => "\x01^(?:" . $route . ")" . $end . "$\x01D",
            'attributes' => array_flip($attributes)
        ];
    }

    /**
     * Return URL attribute
     */
    public function URLAttribute(string $attribute_name, string|int $fallback = ""): string|int
    {
        return $this->url_attribute_data[$attribute_name] ?? $fallback;
    }

    /**
     * Returns a sanitized value for the specified query-string parameter ($_GET['q'])
     */
    public function getParameter(string $parameter): string|int
    {
        return $this->path["query"][$parameter] ?? "";
    }

    /**
     * Load 404 page
     */
    private function load404(): void
    {
        http_response_code(404);
        if (is_callable($this->error_page)) {
            call_user_func($this->error_page);
        }

        exit();
    }
}

<?php

declare(strict_types=1);

namespace League\Route;

use FastRoute\Dispatcher as FastRouteDispatcher;
use FastRoute\Dispatcher\GroupCountBased as GroupCountBasedDispatcher;
use League\Route\Http\Exception\{MethodNotAllowedException, NotFoundException};
use League\Route\Middleware\{MiddlewareAwareInterface, MiddlewareAwareTrait};
use League\Route\Strategy\{StrategyAwareInterface, StrategyAwareTrait, StrategyInterface};
use Override;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

class Dispatcher implements
    DispatcherInterface,
    MiddlewareAwareInterface,
    RequestHandlerInterface,
    StrategyAwareInterface
{
    use MiddlewareAwareTrait;
    use StrategyAwareTrait;

    private readonly FastRouteDispatcher $fastRouteDispatcher;

    /** @var array<int, Route> */
    private readonly array $routeMap;

    /**
     * @param array<mixed> $routesData
     * @param array<int, Route> $routeMap
     */
    public function __construct(
        array $routesData,
        StrategyInterface $strategy,
        array $routeMap,
    ) {
        $this->fastRouteDispatcher = new GroupCountBasedDispatcher($routesData);
        $this->setStrategy($strategy);
        $this->routeMap = $routeMap;
    }

    #[Override]
    public function matchRequest(ServerRequestInterface $request): MatchResult
    {
        $method = $request->getMethod();
        $uri = $request->getUri()->getPath();
        $match = $this->fastRouteDispatcher->dispatch($method, $uri);

        if ($match[0] === FastRouteDispatcher::FOUND) {
            $routes = $this->ensureHandlerIsRoutes($match[1], $method, $uri);

            foreach ($routes as $route) {
                if ($this->isExtraConditionMatch($route, $request)) {
                    return MatchResult::found($route->setPathVars($match[2]));
                }
            }

            return MatchResult::conditionNotMet($routes[0]->setPathVars($match[2]));
        }

        return match ($match[0]) {
            FastRouteDispatcher::METHOD_NOT_ALLOWED => MatchResult::methodNotAllowed((array) $match[1]),
            default => MatchResult::notFound(),
        };
    }

    #[Override]
    public function dispatchRequest(ServerRequestInterface $request): ResponseInterface
    {
        $result = $this->matchRequest($request);

        if ($result->getStatus() === MatchStatus::Found) {
            $route = $result->getRoute();
            $this->setFoundMiddleware($route);
            $request = $this->requestWithRouteAttributes($request, $route);

            return $this->handle($request);
        }

        match ($result->getStatus()) {
            MatchStatus::MethodNotAllowed => $this->setMethodNotAllowedDecoratorMiddleware($result->getAllowedMethods()),
            default => $this->setNotFoundDecoratorMiddleware(),
        };

        return $this->handle($request);
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $middleware = $this->shiftMiddleware();
        return $middleware->process($request, $this);
    }

    /**
     * The handler is the list of route indexes sharing the matched method
     * and pattern; a single index (or a Route) is accepted for data cached
     * by older versions.
     *
     * @return Route[]
     */
    protected function ensureHandlerIsRoutes(mixed $matchingHandler, string $httpMethod, string $uri): array
    {
        if ($matchingHandler instanceof Route) {
            return [$matchingHandler];
        }

        if (is_int($matchingHandler)) {
            $matchingHandler = [$matchingHandler];
        }

        if (is_array($matchingHandler)) {
            $routes = [];
            foreach ($matchingHandler as $index) {
                if (is_int($index) && isset($this->routeMap[$index])) {
                    $routes[] = $this->routeMap[$index];
                }
            }
            if ($routes !== []) {
                return $routes;
            }
        }

        return [new Route($httpMethod, $uri, $matchingHandler)];
    }

    protected function requestWithRouteAttributes(ServerRequestInterface $request, Route $route): ServerRequestInterface
    {
        $routerParams = $route->getVars();

        foreach ($routerParams as $key => $value) {
            $request = $request->withAttribute($key, $value);
        }

        $request = $request->withAttribute(Route::class, $route);

        return $request;
    }

    protected function setFoundMiddleware(Route $route): void
    {
        if ($route->getStrategy() === null) {
            $strategy = $this->getStrategy();

            if (!($strategy instanceof StrategyInterface)) {
                throw new RuntimeException('Cannot determine strategy to use for dispatch of found route');
            }

            $route->setStrategy($strategy);
        }

        $strategy = $route->getStrategy();
        $container = $strategy instanceof ContainerAwareInterface ? $strategy->getContainer() : null;

        foreach ($this->getMiddlewareStack() as $key => $middleware) {
            $this->middleware[$key] = $this->resolveMiddleware($middleware, $container);
        }

        $this->prependMiddleware($strategy->getThrowableHandler());

        if ($group = $route->getParentGroup()) {
            foreach ($group->getMiddlewareStack() as $middleware) {
                $this->middleware($this->resolveMiddleware($middleware, $container));
            }
        }

        foreach ($route->getMiddlewareStack() as $middleware) {
            $this->middleware($this->resolveMiddleware($middleware, $container));
        }

        $this->middleware($route);
    }

    /** @param array<string> $allowed */
    protected function setMethodNotAllowedDecoratorMiddleware(array $allowed): void
    {
        $strategy = $this->getStrategy();

        if (!($strategy instanceof StrategyInterface)) {
            throw new RuntimeException('Cannot determine strategy to use for dispatch of method not allowed route');
        }

        $middleware = $strategy->getMethodNotAllowedDecorator(new MethodNotAllowedException($allowed));
        $this->prependMiddleware($middleware);
    }

    protected function setNotFoundDecoratorMiddleware(): void
    {
        $strategy = $this->getStrategy();

        if (!($strategy instanceof StrategyInterface)) {
            throw new RuntimeException('Cannot determine strategy to use for dispatch of not found route');
        }

        $middleware = $strategy->getNotFoundDecorator(new NotFoundException());
        $this->prependMiddleware($middleware);
    }

    private function isExtraConditionMatch(Route $route, ServerRequestInterface $request): bool
    {
        $scheme = $route->getScheme();
        if ($scheme !== null && $scheme !== $request->getUri()->getScheme()) {
            return false;
        }

        $host = $route->getHost();
        if ($host !== null && $host !== $request->getUri()->getHost()) {
            return false;
        }

        $port = $route->getPort();
        return !($port !== null && $port !== $request->getUri()->getPort());
    }
}

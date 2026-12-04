<?php
declare(strict_types=1);

final class Router
{
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler, array $opts = []): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[0-9]+)', rtrim($pattern, '/')) . '/?$#';
        $this->routes[] = [strtoupper($method), $regex, $handler, $opts];
    }

    public function get(string $p, callable $h, array $o = []): void    { $this->add('GET', $p, $h, $o); }
    public function post(string $p, callable $h, array $o = []): void   { $this->add('POST', $p, $h, $o); }
    public function put(string $p, callable $h, array $o = []): void    { $this->add('PUT', $p, $h, $o); }
    public function delete(string $p, callable $h, array $o = []): void { $this->add('DELETE', $p, $h, $o); }

    public function dispatch(string $method, string $path): void
    {
        $path = '/' . trim($path, '/');
        $methodMatched = false;
        foreach ($this->routes as [$m, $regex, $handler, $opts]) {
            if (!preg_match($regex, $path, $match)) {
                continue;
            }
            $methodMatched = true;
            if ($m !== $method) {
                continue;
            }
            $params = array_map('intval', array_filter($match, 'is_string', ARRAY_FILTER_USE_KEY));

            if (!empty($opts['role'])) {
                Auth::requireRole($opts['role']);
            }
            if (!empty($opts['idempotent'])) {
                if (Idempotency::replay($path)) {
                    return;
                }
                $handler($params);
                Idempotency::store($path);
                return;
            }
            $handler($params);
            return;
        }
        throw $methodMatched
            ? new ApiException('METHOD_NOT_ALLOWED', 'Method not allowed.', 405)
            : new ApiException('NOT_FOUND', 'Endpoint not found.', 404);
    }
}

<?php
declare(strict_types=1);

// Invoked only by probe-schemas.py in a disposable copy of a trusted backend.
// Return handler locations, never a response body, environment or database rows.

function bootGuest(): \SlimCompat\App
{
    $_SERVER['REQUEST_URI'] = '/api/health';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    ob_start();
    try {
        require __DIR__ . '/backend/index.php';
    } finally {
        ob_end_clean();
    }
    if (http_response_code() !== 200) {
        throw new RuntimeException('health');
    }
    foreach (get_defined_vars() as $candidate) {
        if (is_array($candidate)) {
            $candidate = $candidate['app'] ?? null;
        }
        if ($candidate instanceof \SlimCompat\App) {
            return $candidate;
        }
    }
    // A few index files call AppFactory::create()->run() inline.
    $factories = array_values(array_filter(get_declared_classes(),
        static fn (string $name): bool => str_ends_with($name, '\\AppFactory')));
    if (count($factories) !== 1) {
        throw new RuntimeException('router');
    }
    return $factories[0]::create();
}

function operations(\SlimCompat\App $guest): array
{
    $registered = (new ReflectionProperty($guest, 'routes'))->getValue($guest);
    $result = [];
    foreach ($registered as $route) {
        $path = substr($route['regex'], 2, -2);
        foreach ($route['params'] as $param) {
            $path = preg_replace('/' . preg_quote('([^/]+)', '/') . '/', '{' . $param . '}', $path, 1);
        }
        $handler = $route['handler'];
        if (!is_callable($handler)) {
            throw new RuntimeException('handler');
        }
        $function = is_array($handler)
            ? new ReflectionMethod($handler[0], $handler[1])
            : new ReflectionFunction($handler);
        $relative = str_replace('\\', '/', substr($function->getFileName(), strlen(__DIR__) + 1));
        if (!str_starts_with($relative, 'backend/')) {
            throw new RuntimeException('path');
        }
        foreach ($route['methods'] as $method) {
            $key = $method . ' ' . $path;
            if (isset($result[$key])) {
                throw new RuntimeException('duplicate');
            }
            $result[$key] = [$relative . ':' . $function->getStartLine(), $function->getName()];
        }
    }
    ksort($result);
    return $result;
}

try {
    if (PHP_SAPI !== 'cli' || !is_dir(__DIR__ . '/db')
        || getenv('SOFTN_DB_PATH') !== __DIR__ . DIRECTORY_SEPARATOR . 'db' . DIRECTORY_SEPARATOR . 'app.db'
        || file_exists(getenv('SOFTN_DB_PATH'))) {
        throw new RuntimeException('scratch');
    }
    $guest = bootGuest();
    echo json_encode(operations($guest), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    // Do not propagate guest error strings or absolute project paths.
    $safe = ['health', 'router', 'handler', 'path', 'duplicate', 'scratch'];
    fwrite(STDERR, in_array($error->getMessage(), $safe, true) ? $error->getMessage() : 'bootstrap');
    exit(1);
}

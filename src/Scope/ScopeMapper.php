<?php

declare(strict_types=1);

namespace AuthSign\Scope;

/**
 * Maps a request (route + HTTP method) to the scope it requires.
 *
 * Default rule: the module is the first path segment, lowercased; a safe method
 * (GET/HEAD/OPTIONS) needs "module:read", any other method needs "module:write".
 * Per-route overrides win over the default, for the rare action that needs a
 * different scope than its verb implies.
 */
final class ScopeMapper
{
    /** @var array<string,string> exact "module/action" (lowercased) => required scope */
    private array $overrides;

    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /** @param array<string,string> $overrides */
    public function __construct(array $overrides = [])
    {
        $this->overrides = array_change_key_case($overrides, CASE_LOWER);
    }

    public function required(string $route, string $method): string
    {
        $route = strtolower(trim($route, '/'));
        if ($route !== '' && isset($this->overrides[$route])) {
            return $this->overrides[$route];
        }

        $module = $route === '' ? '' : explode('/', $route)[0];
        if ($module === '') {
            return '';
        }

        $action = in_array(strtoupper($method), self::SAFE_METHODS, true) ? 'read' : 'write';

        return $module . ':' . $action;
    }
}

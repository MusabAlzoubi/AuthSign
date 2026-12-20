<?php

declare(strict_types=1);

namespace AuthSign\Scope;

/**
 * Per-route scope overrides: "route" => required scope, as {@see ScopeMapper} and the
 * Yii {@see \AuthSign\Yii\ClientTokenFilter::$scopeOverrides} use them.
 *
 * The route key is what the guard sees: Yii's `$action->getUniqueId()`, i.e.
 * "module/controller/action" with Yii ids (e.g. "orders/item/remove-item"
 * for the URL rule 'GET orders/removeItem' => 'orders/item/remove-item'),
 * lowercased. It is NOT the URL path. The dashboard edits this map; it is exported
 * as PHP or JSON for the API's filter config (or read from a JSON file via
 * ClientTokenFilter::$scopeOverridesFile), so the guard and the catalog agree.
 */
final class ScopeOverrides
{
    public const ROUTE_PATTERN = '#^[a-z0-9][a-z0-9_.-]*(?:/[a-z0-9][a-z0-9_.-]*){0,5}$#';
    public const SCOPE_PATTERN = '/^[a-z0-9][a-z0-9_-]*:(read|write)$/';
    public const MAX_ROUTE = 190;
    public const MAX_ENTRIES = 5000;

    /** @throws \InvalidArgumentException */
    public static function route(string $route): string
    {
        $route = strtolower(trim(trim($route), '/'));
        if ($route === '' || strlen($route) > self::MAX_ROUTE || preg_match(self::ROUTE_PATTERN, $route) !== 1) {
            throw new \InvalidArgumentException('A route is "module/controller/action" (Yii ids: lowercase letters, digits, dot, dash, underscore).');
        }

        return $route;
    }

    /** @throws \InvalidArgumentException */
    public static function scope(string $scope): string
    {
        $scope = strtolower(trim($scope));
        if (preg_match(self::SCOPE_PATTERN, $scope) !== 1) {
            throw new \InvalidArgumentException("Invalid scope '{$scope}'. Use module:read or module:write.");
        }

        return $scope;
    }

    /**
     * @param array<mixed,mixed> $map
     * @return array<string,string> normalised and sorted
     * @throws \InvalidArgumentException
     */
    public static function validate(array $map): array
    {
        if (count($map) > self::MAX_ENTRIES) {
            throw new \InvalidArgumentException('Too many scope overrides (limit ' . self::MAX_ENTRIES . ').');
        }
        $out = [];
        foreach ($map as $route => $scope) {
            if (!is_string($route) || !is_string($scope)) {
                throw new \InvalidArgumentException('Scope overrides must map route strings to scope strings.');
            }
            $out[self::route($route)] = self::scope($scope);
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * @return array<string,string>
     * @throws \InvalidArgumentException
     */
    public static function fromJson(string $json): array
    {
        $map = json_decode($json, true, 4);
        if (!is_array($map) || ($map !== [] && array_keys($map) === range(0, count($map) - 1))) {
            throw new \InvalidArgumentException('The scope overrides file must be a JSON object {"module/controller/action": "module:write"}.');
        }

        return self::validate($map);
    }

    /** @param array<string,string> $map */
    public static function toJson(array $map): string
    {
        $map = self::validate($map);

        return (string) json_encode($map === [] ? new \stdClass() : $map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /**
     * The map as a PHP array literal, for ClientTokenFilter's 'scopeOverrides'. Keys and
     * values are validated (only [a-z0-9/_.:-]), so they need no escaping.
     *
     * @param array<string,string> $map
     */
    public static function toPhp(array $map): string
    {
        $map = self::validate($map);
        $lines = ["<?php", '', '// AuthSign scope overrides (ClientTokenFilter scopeOverrides): Yii route => required scope.', 'return ['];
        foreach ($map as $route => $scope) {
            $lines[] = "    '{$route}' => '{$scope}',";
        }
        $lines[] = '];';

        return implode("\n", $lines) . "\n";
    }
}

<?php

declare(strict_types=1);

namespace AuthSign\Scope\Catalog;

/**
 * Does an action name look like it changes data? Used only to SUGGEST an override for
 * GET operations (OBS-SP-01); a suggestion is never applied automatically.
 *
 * The name is split into words (camelCase, kebab-case, snake_case). It is suspect when
 * it does not start with a read verb (get, list, find …) and one of its words is a
 * write verb. So removeItem, multipleCancel and undoCheckIn are suspect, while
 * getSettings ("settings" ≠ "set"), getAddress and getDischargeTypeList are not.
 */
final class WriteVerbs
{
    public const WRITE = [
        'delete', 'update', 'insert', 'save', 'add', 'remove', 'change', 'set', 'create', 'cancel',
        'reset', 'assign', 'sign', 'submit', 'send', 'edit', 'undo', 'mark', 'discharge', 'complete',
        'restore', 'inactivate', 'activate', 'approve', 'reject', 'upload', 'post', 'put', 'store',
        'modify', 'register', 'unassign', 'revoke', 'close', 'reopen', 'transfer', 'merge', 'move',
    ];

    public const READ = [
        'get', 'list', 'find', 'search', 'check', 'is', 'has', 'can', 'fetch', 'view', 'show', 'print',
        'load', 'read', 'retrieve', 'lookup', 'validate', 'count', 'download', 'export', 'query', 'menu',
        'verify', 'calculate', 'preview', 'report',
    ];

    /** @return string[] lowercased words of an action name */
    public static function words(string $action): array
    {
        $action = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $action);
        $action = (string) preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1 $2', $action);
        $words = preg_split('/[\s_.\-]+/', strtolower($action)) ?: [];

        return array_values(array_filter($words, static function (string $w): bool {
            return $w !== '';
        }));
    }

    public static function suspect(string $action): bool
    {
        $words = self::words($action);
        if ($words === [] || in_array($words[0], self::READ, true)) {
            return false;
        }

        return array_intersect($words, self::WRITE) !== [];
    }
}

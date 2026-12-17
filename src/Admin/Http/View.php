<?php

declare(strict_types=1);

namespace AuthSign\Admin\Http;

/**
 * A tiny server-side renderer: wraps a content template in the layout, with
 * output escaping by default. No template engine, no dependencies.
 */
final class View
{
    private string $dir;
    private string $base;

    public function __construct(string $viewsDir, string $basePath)
    {
        $this->dir = rtrim($viewsDir, '/');
        $this->base = rtrim($basePath, '/');
    }

    /** HTML-escape a value for safe output. */
    public static function e($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /** Render $template inside layout.php and return the full HTML page. */
    public function render(string $template, array $vars = [], array $layoutVars = []): string
    {
        $content = $this->partial($template, $vars);

        return $this->partial('layout', array_merge($layoutVars, [
            'content' => $content,
            'base' => $this->base,
        ]));
    }

    /** Render a single template to a string (no layout). */
    public function partial(string $template, array $vars = []): string
    {
        $file = $this->dir . '/' . $template . '.php';
        $vars['base'] = $vars['base'] ?? $this->base;
        $vars['e'] = [self::class, 'e'];

        extract($vars, EXTR_SKIP);
        ob_start();
        include $file;

        return (string) ob_get_clean();
    }
}

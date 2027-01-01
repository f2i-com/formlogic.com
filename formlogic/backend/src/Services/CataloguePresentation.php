<?php

declare(strict_types=1);

namespace FormLogic\Services;

/** Presentation for reviewed catalogue templates. Never rewrite a saved customer app. */
final class CataloguePresentation
{
    private const RESOURCES = __DIR__ . '/../../resources/';

    public static function registry(): array
    {
        static $catalogue = null;
        if ($catalogue === null) {
            $path = self::RESOURCES . 'catalogue-appearance.json';
            $catalogue = is_readable($path) ? json_decode((string) file_get_contents($path), true) : [];
        }
        return is_array($catalogue) ? $catalogue : [];
    }

    /**
     * Apps that bring their own finished design. They are shown and installed exactly as published:
     * decorate() never matches them. This only says which published pages take the business's colours
     * and logo (see CatalogueBrand), and which schemes their owner is offered first. An earlier version
     * of the same app keeps its entry in registry(), so installed copies look the same as before.
     *
     * @return array<string, array{sha256: string, primary: string, secondary: string, choices: list<array{name: string, primary: string, secondary: string}>}>
     */
    public static function designs(): array
    {
        static $designs = null;
        if ($designs === null) {
            $path = self::RESOURCES . 'catalogue-designs.json';
            $designs = is_readable($path) ? json_decode((string) file_get_contents($path), true) : [];
        }
        return is_array($designs) ? $designs : [];
    }

    /**
     * @param array<string, mixed> $files
     * @return array<string, mixed>
     */
    public static function decorate(string $slug, array $files): array
    {
        $html = $files['index.html'] ?? null;
        if (!is_string($html) || !str_contains($html, '</head>') || str_contains($html, 'data-fl-guest=')) {
            return $files;
        }
        $entry = self::registry()[$slug] ?? null;
        if (!is_array($entry) || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) !== 1) {
            return $files;
        }
        $family = $entry['family'] ?? '';
        $sheet = match ($family) {
            'bundled' => 'marketplace-bundled-demo.css',
            'standard' => 'catalogue-standard.css',
            'custom' => 'catalogue-custom.css',
            'food', 'walking' => 'catalogue-local.css',
            default => null,
        };
        $base = $files[$family === 'bundled' ? 'kit/base.css' : 'app.css'] ?? null;
        if ($sheet === null || !is_string($base) || !is_readable(self::RESOURCES . $sheet)) {
            return $files;
        }
        $hash = hash('sha256', str_replace("\r\n", "\n", $html . "\0" . $base));
        if ($hash !== ($entry['sha256'] ?? null)) {
            return $files;
        }
        $styles = file_get_contents(self::RESOURCES . $sheet);
        if (!$styles) {
            return $files;
        }
        // Only a matched catalogue template may load its own local screen design.
        // A partial resource update falls back to the shared family styles.
        $designPath = self::RESOURCES . 'catalogue-styles/' . $slug . '.css';
        $app = '';
        if (is_readable($designPath)) {
            $design = file_get_contents($designPath);
            if ($design && stripos($design, '</style') === false) {
                if ($family === 'standard') {
                    $layout = self::RESOURCES . 'catalogue-standard-layout.css';
                    if (is_readable($layout)) {
                        $styles .= "\n" . file_get_contents($layout);
                    }
                }
                $styles .= "\n" . $design;
                $app = ' data-fl-app="' . $slug . '"';
            }
        }
        if (stripos($styles, '</style') !== false) {
            return $files;
        }
        $vars = '';
        if (isset($entry['accent']) && preg_match('/^#[0-9a-f]{6}$/D', $entry['accent'])) {
            $vars .= '--catalogue-accent:' . $entry['accent'] . ';';
        }
        if (isset($entry['glyph']) && preg_match('/^[A-Za-z0-9%_.-]+$/D', $entry['glyph'])) {
            $vars .= '--catalogue-icon:url("data:image/svg+xml,' . $entry['glyph'] . '");';
        }
        $mark = isset($entry['glyph']) && $family === 'custom' ? ' data-fl-mark="icon"' : '';
        $attributes = ' data-fl-guest="' . $family . '"' . $app . $mark;
        $html = preg_replace('/<html\b/i', '<html' . $attributes, $html, 1) ?? $html;
        $style = "<style media=\"screen\">html{" . $vars . "}\n" . $styles . "</style>\n";
        $files['index.html'] = str_replace('</head>', $style . '</head>', $html);
        return $files;
    }
}

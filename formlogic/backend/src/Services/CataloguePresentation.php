<?php

declare(strict_types=1);

namespace FormLogic\Services;

/** Presentation for reviewed catalogue templates. Never rewrite a saved customer app. */
final class CataloguePresentation
{
    private const RESOURCES = __DIR__ . '/../../resources/';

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
        static $catalogue = null;
        if ($catalogue === null) {
            $path = self::RESOURCES . 'catalogue-appearance.json';
            $catalogue = is_readable($path) ? json_decode((string) file_get_contents($path), true) : [];
        }
        $entry = $catalogue[$slug] ?? null;
        if (!is_array($entry)) {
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
        if (!$styles || stripos($styles, '</style') !== false) {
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
        $html = preg_replace('/<html\b/i', '<html data-fl-guest="' . $family . '"' . $mark, $html, 1) ?? $html;
        $style = "<style media=\"screen\">html{" . $vars . "}\n" . $styles . "</style>\n";
        $files['index.html'] = str_replace('</head>', $style . '</head>', $html);
        return $files;
    }
}

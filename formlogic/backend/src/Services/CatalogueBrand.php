<?php

declare(strict_types=1);

namespace FormLogic\Services;

/**
 * Owner branding for recognised catalogue apps. Never modifies project sources,
 * installed archive hashes, application data, sharing metadata or other apps.
 */
final class CatalogueBrand
{
    private const RESOURCES = __DIR__ . '/../../resources/';
    private const PNG = 'data:image/png;base64,';

    /** Both swatches form a single choice, independent of the optional logo. */
    public static function sanitize(mixed $input): array
    {
        if (!is_array($input)) {
            return [];
        }
        $result = [];
        $primary = $input['primary'] ?? null;
        $secondary = $input['secondary'] ?? null;
        if (is_string($primary) && is_string($secondary)
            && preg_match('/^#[0-9a-fA-F]{6}$/D', $primary)
            && preg_match('/^#[0-9a-fA-F]{6}$/D', $secondary)) {
            $result = ['primary' => strtolower($primary), 'secondary' => strtolower($secondary)];
        }
        $logo = $input['logo'] ?? null;
        if (is_string($logo) && strlen($logo) <= 100000 && str_starts_with($logo, self::PNG)) {
            $bytes = base64_decode(substr($logo, strlen(self::PNG)), true);
            // Only accept the small square PNG the editor produces. Never put
            // supplied SVG, CSS or arbitrary image URLs into HTML.
            if (is_string($bytes) && str_starts_with($bytes, "\x89PNG\r\n\x1a\n")
                && str_ends_with($bytes, "\0\0\0\0IEND\xaeB\x60\x82")) {
                $info = @getimagesizefromstring($bytes);
                if ($info !== false && $info[0] === 128 && $info[1] === 128 && $info[2] === IMAGETYPE_PNG
                    && (!function_exists('imagecreatefromstring') || @imagecreatefromstring($bytes) !== false)) {
                    $result['logo'] = self::PNG . base64_encode($bytes);
                }
            }
        }
        return $result;
    }

    /** Match raw packs and both generations of FormLogic-styled installations.
     *  Remove only our generated block before comparing to the reviewed digest.
     *  A customer's changed page or base CSS must never be overwritten.
     *  The third value says whether the app brings its own design, and only
     *  takes the business's colours and logo from us. */
    private static function identify(array $files): ?array
    {
        $html = $files['index.html'] ?? null;
        if (!is_string($html) || !isset($files['app.css']) && !isset($files['kit/base.css'])) {
            return null;
        }
        $html = str_replace("\r\n", "\n", $html);
        if (str_contains($html, 'data-fl-guest=')) {
            $start = strpos($html, '<style media="screen">html{');
            $end = strrpos($html, "</style>\n</head>");
            if ($start === false || $end === false || $end <= $start) {
                return null;
            }
            $html = substr($html, 0, $start) . substr($html, $end + strlen("</style>\n"));
            $html = preg_replace('/<html data-fl-guest="[a-z]+"(?: data-fl-app="[a-z0-9-]+")?(?: data-fl-mark="icon")?/', '<html', $html, 1) ?? $html;
        }
        static $byHash = null;
        static $ownByHash = null;
        if ($byHash === null) {
            $byHash = [];
            foreach (CataloguePresentation::registry() as $slug => $entry) {
                $byHash[$entry['sha256']] = $slug;
            }
            $ownByHash = [];
            foreach (CataloguePresentation::designs() as $slug => $entry) {
                $ownByHash[$entry['sha256']] = $slug;
            }
        }
        foreach (['app.css', 'kit/base.css'] as $path) {
            if (!is_string($files[$path] ?? null)) {
                continue;
            }
            $key = hash('sha256', $html . "\0" . str_replace("\r\n", "\n", $files[$path]));
            if (isset($byHash[$key])) {
                return [$byHash[$key], $html, false];
            }
            if (isset($ownByHash[$key])) {
                return [$ownByHash[$key], $html, true];
            }
        }
        return null;
    }

    /** Only the matching app's suggestions are sent to its owner. */
    public static function options(array $files): ?array
    {
        $match = self::identify($files);
        if ($match === null) {
            return null;
        }
        if ($match[2]) {
            $design = CataloguePresentation::designs()[$match[0]];
            return ['slug' => $match[0], 'primary' => $design['primary'], 'secondary' => $design['secondary'], 'choices' => $design['choices']];
        }
        static $palettes = null;
        if ($palettes === null) {
            $path = self::RESOURCES . 'catalogue-palettes.json';
            $palettes = is_readable($path) ? json_decode((string) file_get_contents($path), true) : [];
        }
        $slug = $match[0];
        return isset($palettes[$slug]) ? ['slug' => $slug] + $palettes[$slug] : null;
    }

    private static function rules(string $slug, bool $own = false): ?string
    {
        if ($own) {
            $path = self::RESOURCES . 'catalogue-brand-own.css';
            return is_readable($path) ? (string) file_get_contents($path) : null;
        }
        $family = CataloguePresentation::registry()[$slug]['family'];
        $sheet = match ($family) {
            'custom' => 'catalogue-brand-custom.css',
            'standard', 'food', 'walking' => 'catalogue-brand.css',
            default => null, // Bundled overrides live alongside the bundled kit.
        };
        if ($sheet === null) {
            return '';
        }
        $path = self::RESOURCES . $sheet;
        return is_readable($path) ? (string) file_get_contents($path) : null;
    }

    /** Only a freshly verified guest document can offer a temporary preview.
     * No channel, settings or uploaded bytes are added to an installed project. */
    public static function preview(string $slug, array $files): array
    {
        $match = self::identify($files);
        $own = $match !== null && $match[2] && $match[0] === $slug;
        $styled = $own ? self::markOwn($slug, $files) : CataloguePresentation::decorate($slug, $files);
        if ($styled === $files || !str_contains($styled['index.html'], 'data-fl-app="' . $slug . '"')) {
            return $styled;
        }
        $rules = self::rules($slug, $own);
        if ($rules === null) {
            return $own ? $files : $styled;
        }
        // A private port belongs to this document, unlike a WindowProxy which can navigate.
        // Only accept known colour values and a bounded PNG, never arbitrary CSS or HTML.
        $bridge = <<<'HTML'
<script>
(function () {
  // Kit forms depend on the lists loading behind their first skeleton.
  // Prevent early pointer and keyboard activation from reporting empty data.
  if (document.documentElement.dataset.flGuest === 'bundled') {
    document.addEventListener('DOMContentLoaded', () => {
      const app = document.getElementById('app');
      if (!app) return;
      const sync = () => {
        for (const page of app.querySelectorAll('.tk-page')) {
          if (page.querySelector('.k-skeleton')) {
            for (const button of page.querySelectorAll('button[data-action$="-new"]:enabled, button[data-action="quick-intake"]:enabled')) {
              button.dataset.flWaiting = '';
              button.disabled = true;
              button.setAttribute('aria-busy', 'true');
            }
          } else {
            for (const button of page.querySelectorAll('button[data-fl-waiting]')) {
              delete button.dataset.flWaiting;
              button.disabled = false;
              button.removeAttribute('aria-busy');
            }
          }
        }
      };
      new MutationObserver(sync).observe(app, { childList: true, subtree: true });
      sync();
    }, { once: true });
  }
  if (window.parent === window || typeof MessageChannel !== 'function') return;
  const root = document.documentElement;
  const channel = new MessageChannel();
  const keys = ['primary', 'secondary', 'ink', 'on', 'on-secondary', 'soft', 'paper'];
  channel.port1.onmessage = function (event) {
    const { id, colours, logo } = event.data || {};
    if (!Number.isSafeInteger(id)) return;
    if (colours && !keys.every(k => typeof colours[k] === 'string' && /^#[0-9a-f]{6}$/i.test(colours[k]))) return;
    if (logo && (typeof logo !== 'string' || logo.length > 100000 || !/^data:image\/png;base64,iVBORw0KGgo[A-Za-z0-9+/]+=*$/.test(logo))) return;
    for (const k of keys) root.style.setProperty('--brand-' + k, colours ? colours[k] : '');
    root.style.setProperty('--brand-logo', logo ? 'url("' + logo + '")' : '');
    root.toggleAttribute('data-fl-brand', !!colours);
    root.toggleAttribute('data-fl-logo', !!logo);
    channel.port1.postMessage(id);
  };
  window.parent.postMessage('fl-demo:design', '*', [channel.port2]);
})();
</script>
HTML;
        $insert = '<style media="screen">' . $rules . "</style>\n" . $bridge . "\n";
        $styled['index.html'] = str_replace('</head>', $insert . '</head>', $styled['index.html']);
        return $styled;
    }

    /** An app with its own design gets a name to hang the business's colours on, and nothing else. */
    private static function markOwn(string $slug, array $files): array
    {
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) === 1) {
            $files['index.html'] = preg_replace('/<html\b/i', '<html data-fl-app="' . $slug . '"', $files['index.html'], 1) ?? $files['index.html'];
        }
        return $files;
    }

    /** Render only after admission. This result is never cached as project source. */
    public static function render(array $files, mixed $settings): array
    {
        $brand = self::sanitize($settings);
        if (!$brand || !($match = self::identify($files))) {
            return $files;
        }
        [$slug, $html, $own] = $match;
        $raw = $files;
        $raw['index.html'] = $html;
        $styled = $own ? self::markOwn($slug, $raw) : CataloguePresentation::decorate($slug, $raw);
        $html = $styled['index.html'];
        if (!str_contains($html, 'data-fl-app="' . $slug . '"')) {
            return $files;
        }
        $rules = self::rules($slug, $own);
        if ($rules === null) {
            return $files;
        }
        $attribute = '';
        $vars = '';
        if (isset($brand['primary'], $brand['secondary'])) {
            $attribute .= ' data-fl-brand';
            $a = $brand['primary'];
            $b = $brand['secondary'];
            $ink = $a;
            for ($step = 1; $step <= 10 && self::luminance($ink) > .115; ++$step) {
                $ink = self::mix($a, 1 - $step / 10, 0);
            }
            $vars .= '--brand-primary:' . $a . ';--brand-secondary:' . $b . ';--brand-ink:' . $ink . ';'
                . '--brand-on:' . self::foreground($a) . ';--brand-on-secondary:' . self::foreground($b) . ';'
                . '--brand-soft:' . self::mix($a, .12) . ';--brand-paper:' . self::mix($b, .065) . ';';
        }
        if (isset($brand['logo'])) {
            $attribute .= ' data-fl-logo';
            $vars .= '--brand-logo:url("' . $brand['logo'] . '");';
        }
        $html = preg_replace('/<html\b/', '<html' . $attribute, $html, 1) ?? $html;
        $style = '<style media="screen">html[data-fl-app]{' . $vars . "}\n" . $rules . "</style>\n";
        $styled['index.html'] = str_replace('</head>', $style . '</head>', $html);
        return $styled;
    }

    private static function mix(string $hex, float $weight, int $base = 255): string
    {
        $colour = '#';
        foreach ([1, 3, 5] as $i) {
            $channel = hexdec(substr($hex, $i, 2));
            $colour .= sprintf('%02x', (int) round($weight * $channel + (1 - $weight) * $base));
        }
        return $colour;
    }

    private static function luminance(string $hex): float
    {
        $total = 0.0;
        foreach ([1 => .2126, 3 => .7152, 5 => .0722] as $i => $weight) {
            $x = hexdec(substr($hex, $i, 2)) / 255;
            $total += $weight * ($x <= .04045 ? $x / 12.92 : (($x + .055) / 1.055) ** 2.4);
        }
        return $total;
    }

    private static function foreground(string $hex): string
    {
        return self::luminance($hex) > .179 ? '#000000' : '#ffffff';
    }
}

<?php

namespace Tests\Feature;

use Tests\TestCase;

/** The interface is flat: solid fills, no gradients, shadows or big rounded corners. */
class FlatStyleGuardTest extends TestCase
{
    public function test_stylesheet_is_flat(): void
    {
        $css = file_get_contents(public_path('css/app.css'));
        $this->assertStringNotContainsString('gradient', strtolower($css));
        $this->assertStringNotContainsString('text-shadow', strtolower($css));
        preg_match_all('/(--[\w-]+)\s*:\s*([^;}]+)/', $css, $vars, PREG_SET_ORDER);
        $custom = [];
        foreach ($vars as $v) {
            $custom[$v[1]] = trim($v[2]);
        }
        $shadows = [];
        preg_match_all('/box-shadow\s*:\s*([^;}]+)/i', $css, $m);
        foreach ($m[1] as $v) {
            $shadows[] = trim($v);
        }
        foreach ($custom as $name => $v) {
            if (str_starts_with($name, '--shadow')) {
                $shadows[] = $v;
            }
        }
        $this->assertNotEmpty($shadows);
        foreach ($shadows as $v) {
            $v = preg_replace_callback('/var\((--[\w-]+)\)/', fn ($x) => $custom[$x[1]] ?? 'BAD', $v);
            $this->assertNeutralShadow($v);
        }
        preg_match_all('/border-radius\s*:\s*([^;}]+)/i', $css, $r);
        foreach ($r[1] as $v) {
            $v = preg_replace_callback('/var\((--[\w-]+)\)/', fn ($x) => $custom[$x[1]] ?? 'BAD', $v);
            foreach (preg_split('/[\s\/]+/', trim($v)) as $part) {
                if (preg_match('/^([\d.]+)px$/', $part, $n)) {
                    $this->assertLessThanOrEqual(6, (float) $n[1], 'border-radius too large: '.$v);
                } elseif (preg_match('/%|rem|em$|BAD/', $part)) {
                    $this->fail('border-radius must be in px and at most 6px: '.$v);
                }
            }
        }
    }

    /** A plain, soft, neutral shadow: black at some opacity, blur up to 8px, spread up to 1px, not inset. */
    private function assertNeutralShadow(string $value): void
    {
        $value = strtolower(trim($value));
        if ($value === 'none') {
            $this->addToAssertionCount(1);

            return;
        }
        $this->assertStringNotContainsString('inset', $value, 'inset shadow: '.$value);
        $layers = preg_split('/,(?![^(]*\))/', $value);
        foreach ($layers as $layer) {
            $this->assertMatchesRegularExpression('/^\s*(-?[\d.]+)(px)?\s+(-?[\d.]+)(px)?\s+([\d.]+)(px)?(\s+(-?[\d.]+)(px)?)?\s+rgba\(\s*0\s*,\s*0\s*,\s*0\s*,\s*[\d.]+\s*\)\s*$/', $layer, 'shadow must be neutral black: '.$value);
            preg_match('/^\s*(-?[\d.]+)(?:px)?\s+(-?[\d.]+)(?:px)?\s+([\d.]+)(?:px)?(?:\s+(-?[\d.]+)(?:px)?)?/', $layer, $n);
            $this->assertLessThanOrEqual(8, (float) $n[3], 'shadow blur above 8px: '.$value);
            $this->assertLessThanOrEqual(1, (float) ($n[4] ?? 0), 'shadow spread above 1px: '.$value);
        }
    }

    public function test_views_have_no_shadow_or_gradient_in_style_attributes(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));
        foreach ($it as $f) {
            if (! $f->isFile() || ! str_ends_with($f->getFilename(), '.blade.php')) {
                continue;
            }
            preg_match_all('/style="([^"]*)"/i', file_get_contents($f->getPathname()), $m);
            foreach ($m[1] as $style) {
                $this->assertDoesNotMatchRegularExpression('/gradient|text-shadow|inset|box-shadow\\s*:[^;]*(#|rgb|hsl)/i', $style, $f->getPathname().' has a non-flat inline style');
            }
        }
    }

    public function test_notices_buttons_and_tabs_use_solid_fills(): void
    {
        $css = file_get_contents(public_path('css/app.css'));
        $this->assertMatchesRegularExpression('/\.alert\.error[^{]*\{[^}]*background:\s*var\(--danger\)/', $css);
        $this->assertMatchesRegularExpression('/\.btn\s*\{[^}]*border:\s*0/', $css);
        $this->assertMatchesRegularExpression('/\.tabs a\[aria-current="page"\]\s*\{[^}]*background:\s*var\(--accent\)/', $css);
    }

    public function test_button_types_have_their_own_flat_colours_and_disabled_is_not_faded(): void
    {
        $css = file_get_contents(public_path('css/app.css'));
        foreach (['--btn-bg: #4b5563', '--btn-bg: var(--danger)', '--btn-bg: #e3b341', '--btn-off:'] as $needle) {
            $this->assertStringContainsString($needle, $css);
        }
        $this->assertMatchesRegularExpression('/\.btn\[disabled\][^{]*\{[^}]*background:\s*var\(--btn-off\)[^}]*opacity:\s*1/', $css);
    }
}

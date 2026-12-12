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
        preg_match_all('/box-shadow\s*:\s*([^;}]+)/i', $css, $m);
        foreach ($m[1] as $v) {
            $this->assertSame('none', strtolower(trim($v)), 'box-shadow must be none, found: '.$v);
        }
        preg_match_all('/border-radius\s*:\s*([^;}]+)/i', $css, $r);
        foreach ($r[1] as $v) {
            foreach (preg_split('/[\s\/]+/', trim($v)) as $part) {
                if (preg_match('/^([\d.]+)px$/', $part, $n)) {
                    $this->assertLessThanOrEqual(3, (float) $n[1], 'border-radius too large: '.$v);
                } elseif (preg_match('/%|rem|em$/', $part)) {
                    $this->fail('border-radius must be in px and at most 3px: '.$v);
                }
            }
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
                $this->assertDoesNotMatchRegularExpression('/shadow|gradient/i', $style, $f->getPathname().' has a non-flat inline style');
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
}

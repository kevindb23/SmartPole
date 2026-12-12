<?php

namespace Tests\Feature;

use Tests\TestCase;

class FontTest extends TestCase
{
    public function test_poppins_files_are_bundled(): void
    {
        foreach ([400, 500, 600, 700] as $w) {
            $f = public_path("fonts/poppins/poppins-latin-{$w}-normal.woff2");
            $this->assertFileExists($f);
            $this->assertSame('wOF2', substr(file_get_contents($f), 0, 4), "weight {$w} is not a woff2 file");
        }
        $this->assertFileExists(public_path('fonts/poppins/LICENSE.txt'));
    }

    public function test_stylesheet_declares_poppins_and_uses_it_as_the_default(): void
    {
        $css = file_get_contents(public_path('css/app.css'));
        foreach ([400, 500, 600, 700] as $w) {
            $this->assertMatchesRegularExpression("/@font-face\\s*\\{[^}]*font-family:\\s*'Poppins'[^}]*font-weight:\\s*{$w}[^}]*font-display:\\s*swap[^}]*poppins-latin-{$w}-normal\\.woff2/", $css);
        }
        $this->assertMatchesRegularExpression("/--font:\\s*'Poppins',\\s*system-ui/", $css);
        $this->assertMatchesRegularExpression('/body\s*\{[^}]*font-family:\s*var\(--font\)/', $css);
        $this->assertMatchesRegularExpression('/button, input, select, textarea\s*\{\s*font-family:\s*inherit/', $css);
        $this->assertStringNotContainsString('fonts.googleapis', $css);
        // every url() in the font-face rules must point at a file that exists
        preg_match_all("#url\\('\\.\\./(fonts/[^']+)'\\)#", $css, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $rel) {
            $this->assertFileExists(public_path($rel));
        }
    }

    public function test_layouts_preload_the_regular_weight(): void
    {
        foreach (['app', 'guest'] as $layout) {
            $src = file_get_contents(resource_path("views/layouts/{$layout}.blade.php"));
            $this->assertStringContainsString("fonts/poppins/poppins-latin-400-normal.woff2", $src);
            $this->assertStringContainsString('as="font" type="font/woff2" crossorigin', $src);
        }
        $html = $this->get('/login')->assertOk()->getContent();
        $this->assertStringContainsString('rel="preload"', $html);
        $this->assertStringNotContainsString('fonts.googleapis', $html);
    }
}

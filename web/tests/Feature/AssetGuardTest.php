<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Assets;
use Symfony\Component\Process\Process;

class AssetGuardTest extends FeatureTestCase
{
    /** every css/js file the views reference through asset() or Assets::url() */
    private function referencedAssets(): array
    {
        $found = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));
        foreach ($it as $f) {
            if (! $f->isFile() || ! str_ends_with($f->getFilename(), '.blade.php')) {
                continue;
            }
            preg_match_all("/(?:asset|Assets::url)\\(\\s*['\"]([^'\"]+)['\"]/", file_get_contents($f->getPathname()), $m);
            foreach ($m[1] as $p) {
                $found[$p] = true;
            }
        }

        return array_keys($found);
    }

    public function test_every_referenced_asset_exists_and_is_tracked_by_git(): void
    {
        $paths = $this->referencedAssets();
        $this->assertContains('css/app.css', $paths);
        $this->assertContains('js/app.js', $paths);

        $git = new Process(['git', 'rev-parse', '--show-toplevel'], base_path());
        $git->run();
        $tracked = null;
        if ($git->isSuccessful()) {
            $ls = new Process(['git', 'ls-files', '--', 'public'], base_path());
            $ls->run();
            $tracked = array_filter(explode("\n", str_replace('\\', '/', trim($ls->getOutput()))));
        }
        foreach ($paths as $p) {
            $this->assertFileExists(public_path($p), $p.' is referenced by a view but missing');
            if ($tracked) {
                $this->assertContains('web/public/'.$p, array_map(fn ($x) => str_starts_with($x, 'web/') ? $x : 'web/'.$x, $tracked), $p.' exists locally but is not tracked by git, so a fresh clone would lack it');
            }
        }
    }

    public function test_stylesheet_and_scripts_carry_a_version_query_string(): void
    {
        $this->assertMatchesRegularExpression('#/css/app\.css\?v=[0-9A-Za-z.%_-]+-\d+#', Assets::url('css/app.css'));
        $admin = User::factory()->admin()->create();
        $html = $this->actingAs($admin)->get('/dashboard')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="[^"]*/css/app\.css\?v=#', $html);
        $this->assertMatchesRegularExpression('#<script src="[^"]*/js/app\.js\?v=#', $html);
        \Auth::logout();
        $guest = $this->get('/login')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#/css/app\.css\?v=#', $guest);
        $this->assertStringContainsString(rawurlencode(config('signage.version')), Assets::url('css/app.css'));
    }

    public function test_sidebar_markup_has_the_expected_structure(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Alexandra Longname-Example Administrator']);
        $html = $this->actingAs($admin)->get('/dashboard')->assertOk()->getContent();
        $this->assertStringContainsString('class="nav-label"', $html);
        $this->assertGreaterThanOrEqual(4, substr_count($html, 'class="nav-label"'));
        $this->assertGreaterThanOrEqual(10, substr_count($html, 'class="nav-icon"'));
        $this->assertMatchesRegularExpression('#<span class="avatar" aria-hidden="true">[A-Z]{1,2}</span><span class="nav-who"><span class="nav-name">Alexandra Longname-Example Administrator</span><span class="nav-role">Administrator#', $html);
        foreach (['Dashboard', 'Files', 'Devices', 'Users', 'System update'] as $label) {
            $this->assertStringContainsString('<span>'.$label.'</span>', $html);
        }
    }

    public function test_stylesheet_contains_the_sidebar_and_layout_rules(): void
    {
        $css = file_get_contents(public_path('css/app.css'));
        $this->assertMatchesRegularExpression('/\.nav ul[^{]*\{[^}]*list-style:\s*none/', $css);
        $this->assertMatchesRegularExpression('/\.nav-icon\s*\{[^}]*flex:\s*none[^}]*width:\s*18px[^}]*height:\s*18px/', $css);
        $this->assertMatchesRegularExpression('/\.nav-who\s*\{[^}]*flex-direction:\s*column/', $css);
        $this->assertMatchesRegularExpression('/\.main\s*\{[^}]*min-width:\s*0/', $css);
        $this->assertStringContainsString('body { overflow-x: hidden; }', $css);
    }
}

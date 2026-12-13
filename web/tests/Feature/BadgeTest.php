<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Blade;

class BadgeTest extends FeatureTestCase
{
    public function test_known_statuses_map_to_variants_and_unknown_to_neutral(): void
    {
        $expect = [
            'Active' => 'ok', 'Verified' => 'ok', 'online' => 'ok', 'playing' => 'ok', 'successful' => 'ok', 'Paired' => 'ok',
            'Suspended' => 'warn', 'Expired' => 'warn', 'Stale' => 'warn',
            'offline' => 'bad', 'failed' => 'bad', 'Error' => 'bad', 'Blocked' => 'bad',
            'idle' => 'neutral', 'Pending' => 'neutral', 'Unverified' => 'neutral', 'something odd' => 'neutral',
        ];
        foreach ($expect as $status => $variant) {
            $html = Blade::render('<x-badge :status="$s"/>', ['s' => $status]);
            $this->assertMatchesRegularExpression('/<span class="badge '.$variant.'[ "]/', $html, $status.' should be '.$variant);
        }
        $this->assertStringContainsString('badge ok live', Blade::render('<x-badge status="online"/>'));
    }

    public function test_badge_text_is_escaped(): void
    {
        $html = Blade::render('<x-badge :status="$s"/>', ['s' => '<script>alert(1)</script>']);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_badge_css_is_flat_and_small(): void
    {
        $css = file_get_contents(public_path('css/app.css'));
        $tail = substr($css, strrpos($css, '/* ---- Status badge'));
        $rule = substr($tail, 0, strpos($tail, '}'));
        $this->assertStringContainsString('border: 0', $rule);
        $this->assertStringContainsString('border-radius: var(--radius)', $rule);
        $this->assertStringContainsString('box-shadow: none', $rule);
        $this->assertStringContainsString('font-size: 12px', $rule);
        $this->assertStringContainsString('font-weight: 500', $rule);
        $this->assertStringContainsString('padding: 2px 8px', $rule);
        $this->assertStringNotContainsString('gradient', $rule);
        $this->assertStringNotContainsString('rgba', substr($tail, 0, strpos($tail, '/* ---- Weights')));
    }

    public function test_table_cells_and_buttons_are_never_bold(): void
    {
        $css = file_get_contents(public_path('css/app.css'));
        $this->assertMatchesRegularExpression('/tbody td, tbody td a, tbody td strong, tbody td b[^{]*\{\s*font-weight:\s*400/', $css);
        $this->assertDoesNotMatchRegularExpression('/\.btn[^{]*\{[^}]*font-weight:\s*(6|7|8|9)00/', substr($css, strrpos($css, '/* ---- Weights')));
        $this->assertMatchesRegularExpression('/thead th\s*\{[^}]*font-weight:\s*600/', $css);
        // Nothing inside a table body is bold or medium weight: badges and buttons in rows are regular too.
        $this->assertMatchesRegularExpression('/tbody td \.badge, tbody td \.btn[^{]*\{\s*font-weight:\s*400/', $css);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));
        foreach ($it as $f) {
            if (! $f->isFile() || str_contains($f->getPathname(), 'mail')) {
                continue;
            }
            preg_match_all('#<td\b[^>]*>.*?</td>#s', file_get_contents($f->getPathname()), $cells);
            foreach ($cells[0] as $cell) {
                $this->assertDoesNotMatchRegularExpression('#<(strong|b)\b#', $cell, $f->getPathname().' has bold text in a table cell');
            }
            $this->assertDoesNotMatchRegularExpression('#class="(badge|txt-(ok|bad|warn|info))[ "]#', file_get_contents($f->getPathname()), $f->getPathname().' hand-writes status markup; use <x-badge>');
        }
    }

    public function test_user_and_device_status_columns_render_badges(): void
    {
        $admin = User::factory()->admin()->create();
        $html = $this->actingAs($admin)->get('/users')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<span class="badge ok">Active<\/span>/', $html);
        $this->assertMatchesRegularExpression('/<span class="badge ok">Verified<\/span>/', $html);
        $this->assertStringNotContainsString('txt-ok', $html);
        $s = $this->scenario();
        $devices = $this->actingAs($s['owner'])->get(route('devices.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<span class="badge (?:ok live|bad)">(?:Online|Offline)<\/span>/', $devices);
    }
}

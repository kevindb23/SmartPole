<?php

namespace Tests\Feature;

use App\Models\User;

class HeaderLayoutTest extends FeatureTestCase
{
    private function page(string $uri = '/dashboard'): string
    {
        $admin = User::factory()->admin()->create(['name' => 'Header Tester']);

        return $this->actingAs($admin)->get($uri)->assertOk()->getContent();
    }

    public function test_header_has_toggle_download_help_and_account_menu(): void
    {
        $html = $this->page();
        $this->assertStringContainsString('<header class="topbar">', $html);
        $this->assertMatchesRegularExpression('#<button type="button" class="topbar-toggle" id="nav-toggle" aria-controls="sidebar" aria-expanded="true"#', $html);
        $this->assertMatchesRegularExpression('#<a class="topbar-link" href="[^"]*/player"[^>]*>.*?<span>Download</span>#s', $html);
        $this->assertMatchesRegularExpression('#<a class="topbar-link" href="https://github\.com/[^"]+" target="_blank" rel="noopener noreferrer">.*?<span>Help</span>#s', $html);
        $this->assertMatchesRegularExpression('#id="account-btn" aria-haspopup="true" aria-expanded="false" aria-controls="account-list"#', $html);
        $this->assertStringContainsString('Header Tester', $html);
        $this->assertSame(1, substr_count($html, 'id="nav-toggle"'));
        $this->assertStringNotContainsString('class="menu-toggle"', $html);
    }

    public function test_account_menu_has_profile_and_a_post_sign_out_form_with_csrf(): void
    {
        $html = $this->page();
        preg_match('#<ul class="account-list".*?</ul>#s', $html, $m);
        $menu = $m[0] ?? '';
        $this->assertStringContainsString('href="'.route('profile').'"', $menu);
        $this->assertMatchesRegularExpression('#<form method="POST" action="[^"]*/logout">\s*<input type="hidden" name="_token"#', $menu);
        $this->assertStringContainsString('<span>Sign out</span>', $menu);
        $this->assertStringNotContainsString('class="nav-foot"', $html);
    }

    public function test_breadcrumb_follows_the_page_title(): void
    {
        $this->assertMatchesRegularExpression('#<ol class="breadcrumb">\s*<li aria-current="page">Dashboard</li>#', $this->page('/dashboard'));
        $devices = $this->page('/devices');
        $this->assertMatchesRegularExpression('#<li><a href="[^"]*/dashboard">Dashboard</a></li>\s*<li aria-current="page"><svg class="btn-icon crumb-sep"[^>]*aria-hidden="true"[^>]*>.*?</svg>Devices</li>#s', $devices);
    }

    public function test_every_main_page_renders_inside_the_new_layout(): void
    {
        foreach (['/dashboard', '/files', '/playlists/loopback', '/apps', '/devices', '/broadcasts', '/users', '/system-update', '/player', '/profile'] as $uri) {
            $this->assertStringContainsString('class="titlebar"', $this->page($uri), $uri);
        }
    }

    public function test_guest_pages_keep_their_own_layout(): void
    {
        foreach (['/login', '/register'] as $uri) {
            $html = $this->get($uri)->assertOk()->getContent();
            $this->assertStringNotContainsString('class="topbar"', $html);
        }
    }
}

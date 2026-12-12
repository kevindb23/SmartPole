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
        $this->assertMatchesRegularExpression('#<ol class="breadcrumb">\s*<li aria-current="page"><span class="crumb-text" title="Dashboard">Dashboard</span></li>#', $this->page('/dashboard'));
        $devices = $this->page('/devices');
        $this->assertMatchesRegularExpression('#<li><a href="[^"]*/dashboard" title="Dashboard">Dashboard</a></li>\s*<li aria-current="page"><svg class="btn-icon crumb-sep"[^>]*aria-hidden="true"[^>]*>.*?</svg><span class="crumb-text" title="Devices">Devices</span></li>#s', $devices);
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
    private function crumbs(string $html): string
    {
        preg_match('#<ol class="breadcrumb">.*?</ol>#s', $html, $m);

        return $m[0] ?? '';
    }

    public function test_detail_pages_show_a_multi_level_trail_in_the_header(): void
    {
        $s = $this->scenario();
        $o = $s['owner'];
        $cases = [
            [route('broadcasts.show', $s['b']), ['Dashboard', 'Broadcasts', 'Everything']],
            [route('devices.show', $s['d1']), ['Dashboard', 'Devices', 'Lobby']],
            [route('playlists.show', $s['pl']), ['Dashboard', 'Loopback playlists', 'Main loop']],
        ];
        $admin = User::factory()->admin()->create();
        $target = User::factory()->create();
        $cases[] = [route('users.edit', $target), ['Dashboard', 'Users', $target->name], $admin];
        $cases[] = [route('users.create'), ['Dashboard', 'Users', 'Create user'], $admin];
        foreach ($cases as $case) {
            [$url, $labels] = $case;
            $html = $this->actingAs($case[2] ?? $o)->get($url)->assertOk()->getContent();
            $trail = $this->crumbs($html);
            preg_match_all('#title="([^"]*)"#', $trail, $m);
            $this->assertSame($labels, array_map('html_entity_decode', $m[1]), $url);
            $this->assertSame(count($labels) - 1, substr_count($trail, '<a '), 'parents are links: '.$url);
            $this->assertSame(1, substr_count($trail, 'aria-current="page"'), $url);
        }
    }

    public function test_folder_pages_extend_the_files_trail(): void
    {
        $o = $this->owner();
        $parent = \App\Models\Folder::create(['account_id' => $o->accountId(), 'name' => 'Promo', 'parent_id' => null]);
        $child = \App\Models\Folder::create(['account_id' => $o->accountId(), 'name' => 'Summer', 'parent_id' => $parent->id]);
        $trail = $this->crumbs($this->actingAs($o)->get(route('files.index', ['folder' => $child->id]))->assertOk()->getContent());
        preg_match_all('#title="([^"]*)"#', $trail, $m);
        $this->assertSame(['Dashboard', 'Files', 'Promo', 'Summer'], $m[1]);
    }

    /** One trail only: no view outside the layout may draw a second breadcrumb or "Back to" link. */
    public function test_no_view_renders_a_second_breadcrumb(): void
    {
        $dir = resource_path('views');
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
        foreach ($it as $f) {
            if (! str_ends_with($f->getPathname(), '.blade.php') || str_contains(str_replace('\\', '/', $f->getPathname()), 'views/layouts/')) {
                continue;
            }
            $src = file_get_contents($f->getPathname());
            $this->assertDoesNotMatchRegularExpression('/class="[^"]*\b(breadcrumb|crumbs)\b[^"]*"(?![^>]*id="pk-crumbs")/', preg_replace('/<nav class="crumbs" id="pk-crumbs"/', '', $src), $f->getFilename().' has its own breadcrumb');
            $this->assertStringNotContainsString('Back to ', $src, $f->getFilename());
        }
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;

class SmokeTest extends FeatureTestCase
{
    public function test_every_get_page_renders_for_seeded_demo_user(): void
    {
        $this->seed(DatabaseSeeder::class);
        $u = User::whereNull('parent_id')->orderBy('id')->first();
        $this->assertNotNull($u, 'seeder creates an owner');
        $this->actingAs($u);

        $urls = [
            route('dashboard'), route('files.index'), route('playlists.index', 'loopback'), route('playlists.index', 'advertising'),
            route('apps.index'), route('devices.index'), route('devices.index', ['tab' => 'settings']), route('broadcasts.index'),
        ];
        foreach (['general', 'profile', 'users'] as $t) {
            $urls[] = route('profile', ['tab' => $t]);
        }
        foreach (\App\Models\Playlist::where('account_id', $u->id)->get() as $p) {
            foreach (['info', 'content', 'properties'] as $t) {
                $urls[] = route('playlists.show', [$p, 'tab' => $t]);
            }
            $urls[] = route('tracks.create', $p);
        }
        foreach (\App\Models\WidgetApp::where('account_id', $u->id)->get() as $a) {
            $urls[] = route('apps.show', $a);
        }
        foreach (\App\Models\Device::where('account_id', $u->id)->get() as $d) {
            foreach (['device', 'tasks', 'manage'] as $t) {
                $urls[] = route('devices.show', [$d, 'tab' => $t]);
            }
        }
        foreach (\App\Models\Broadcast::where('account_id', $u->id)->get() as $b) {
            foreach (['status', 'content', 'properties', 'devices', 'history'] as $t) {
                $urls[] = route('broadcasts.show', [$b, 'tab' => $t]);
            }
        }
        foreach (\App\Models\Folder::where('account_id', $u->id)->get() as $f) {
            $urls[] = route('files.index', ['folder' => $f->id]);
        }
        foreach ($urls as $url) {
            $r = $this->get($url);
            $r->assertOk();
            $this->assertStringNotContainsString('Undefined', $r->getContent(), $url);
            $this->assertStringNotContainsString('Whoops', $r->getContent(), $url);
            $this->assertStringNotContainsString('@csrf', $r->getContent(), $url);
            $this->assertStringNotContainsString('{{', $r->getContent(), $url);
        }
        $this->getJson(route('files.picker'))->assertOk();
        $this->getJson(route('devices.poll'))->assertOk();
    }

    public function test_pages_render_with_populated_data_for_fresh_account(): void
    {
        $s = $this->scenario();
        $app = $this->widgetApp($s['owner'], 'scrolling_text', ['text' => 'Hello']);
        $this->urlTrack($s['pl'], ['position' => 7, 'source' => 'widget', 'app_id' => $app->id, 'url' => null, 'url_type' => null]);
        $ad = $this->playlist($s['owner'], 'advertising');
        $this->urlTrack($ad, ['interval_min' => 5]);
        $this->actingAs($s['owner']);
        $urls = [route('dashboard'), route('files.index'), route('playlists.index', 'loopback'), route('playlists.index', 'advertising'), route('apps.index'), route('apps.show', $app), route('devices.index'), route('broadcasts.index')];
        foreach (['info', 'content', 'properties'] as $t) {
            $urls[] = route('playlists.show', [$s['pl'], 'tab' => $t]);
            $urls[] = route('playlists.show', [$ad, 'tab' => $t]);
        }
        $urls[] = route('tracks.create', $s['pl']);
        foreach (['device', 'tasks', 'manage'] as $t) {
            $urls[] = route('devices.show', [$s['d1'], 'tab' => $t]);
        }
        foreach (['status', 'content', 'properties', 'devices', 'history'] as $t) {
            $urls[] = route('broadcasts.show', [$s['b'], 'tab' => $t]);
        }
        $s['b']->update(['status' => 'playing']);
        $urls[] = route('dashboard');
        $urls[] = route('broadcasts.show', $s['b']);
        foreach ($urls as $u) {
            $r = $this->get($u);
            $r->assertOk();
            $this->assertStringNotContainsString('Undefined', $r->getContent(), $u);
            $this->assertStringNotContainsString('Whoops', $r->getContent(), $u);
        }
    }

    public function test_sub_user_pages_render_without_manage_permissions(): void
    {
        $s = $this->scenario();
        $sub = $this->subUser($s['owner'], ['devices.view']);
        $this->actingAs($sub);
        foreach ([route('dashboard'), route('files.index'), route('playlists.index', 'loopback'), route('apps.index'), route('devices.index'), route('devices.show', $s['d1']), route('broadcasts.index'), route('broadcasts.show', $s['b']), route('playlists.show', $s['pl']), route('profile')] as $u) {
            $this->get($u)->assertOk();
        }
    }

    public function test_unknown_route_404(): void
    {
        $this->actingAs($this->owner())->get('/nope')->assertNotFound();
    }
}

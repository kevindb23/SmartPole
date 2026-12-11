<?php

namespace Tests\Feature;

use App\Models\Playlist;
use App\Models\WidgetApp;

class AppsTest extends FeatureTestCase
{
    public function test_index_and_show_render(): void
    {
        $o = $this->owner();
        $a = $this->widgetApp($o, 'clock');
        $r = $this->actingAs($o)->get(route('apps.index'))->assertOk();
        $r->assertViewHasAll(['apps', 'types']);
        $this->assertSame(array_keys(WidgetApp::TYPES), array_keys($r->viewData('types')));
        $this->actingAs($o)->get(route('apps.show', $a))->assertOk()->assertViewHasAll(['app', 'types']);
    }

    public function test_create_each_type(): void
    {
        $o = $this->owner();
        $payloads = [
            'scrolling_text' => ['text' => 'Welcome to our shop', 'speed' => 'fast'],
            'clock' => ['format' => '24h'],
            'compact_clock' => ['format' => '24h'],
            'weather' => ['city' => 'Berlin', 'units' => 'metric'],
            'compact_weather' => ['city' => 'Berlin', 'units' => 'metric'],
            'digital_board' => ['title' => 'Menu', 'lines' => "Specials today\nSoup 4.50"],
        ];
        foreach ($payloads as $type => $config) {
            $this->actingAs($o)->post(route('apps.store'), ['name' => "App $type", 'type' => $type, 'config' => $config])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertDatabaseHas('apps', ['name' => "App $type", 'type' => $type, 'account_id' => $o->id]);
        }
        $this->assertSame(6, WidgetApp::count());
    }

    public function test_create_validates_name_and_type(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->post(route('apps.store'), ['name' => '', 'type' => 'clock'])->assertSessionHasErrors('name');
        $this->actingAs($o)->post(route('apps.store'), ['name' => 'x', 'type' => 'nonsense'])->assertSessionHasErrors('type');
        $this->assertDatabaseCount('apps', 0);
    }

    public function test_scrolling_text_requires_text(): void
    {
        $o = $this->owner();
        $this->actingAs($o)->post(route('apps.store'), ['name' => 'x', 'type' => 'scrolling_text', 'config' => ['text' => '']])->assertSessionHasErrors();
        $this->assertDatabaseCount('apps', 0);
    }

    public function test_update_app(): void
    {
        $o = $this->owner();
        $a = $this->widgetApp($o, 'scrolling_text', ['text' => 'old']);
        $this->actingAs($o)->put(route('apps.update', $a), ['name' => 'Renamed', 'type' => 'scrolling_text', 'config' => ['text' => 'new text', 'speed' => 'slow']])
            ->assertRedirect()->assertSessionHasNoErrors();
        $a->refresh();
        $this->assertSame('Renamed', $a->name);
        $this->assertSame('new text', $a->config['text']);
    }

    public function test_update_bumps_playlists_using_app(): void
    {
        $o = $this->owner();
        $a = $this->widgetApp($o, 'scrolling_text', ['text' => 'old']);
        $p = $this->playlist($o);
        $this->urlTrack($p, ['source' => 'widget', 'app_id' => $a->id, 'url' => null, 'url_type' => null]);
        $v = $p->version;
        $this->actingAs($o)->put(route('apps.update', $a), ['name' => 'N', 'type' => 'scrolling_text', 'config' => ['text' => 'changed']]);
        $this->assertGreaterThan($v, $p->fresh()->version);
    }

    public function test_delete_app_removes_tracks(): void
    {
        $o = $this->owner();
        $a = $this->widgetApp($o);
        $p = $this->playlist($o);
        $this->urlTrack($p, ['source' => 'widget', 'app_id' => $a->id, 'url' => null, 'url_type' => null]);
        $this->actingAs($o)->delete(route('apps.destroy', $a))->assertRedirect();
        $this->assertDatabaseMissing('apps', ['id' => $a->id]);
        $this->assertSame(0, $p->tracks()->count());
    }

    public function test_create_playlist_from_app(): void
    {
        $o = $this->owner();
        $a = $this->widgetApp($o, 'clock');
        $this->actingAs($o)->post(route('apps.playlist', $a))->assertRedirect();
        $p = Playlist::where('account_id', $o->id)->first();
        $this->assertNotNull($p);
        $this->assertSame('loopback', $p->kind);
        $this->assertSame(1, $p->tracks()->count());
        $t = $p->tracks()->first();
        $this->assertSame('widget', $t->source);
        $this->assertSame($a->id, $t->app_id);
        $this->assertGreaterThan(0, (int) $t->duration_sec);
    }
}

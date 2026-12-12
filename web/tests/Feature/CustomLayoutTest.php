<?php

namespace Tests\Feature;

use App\Models\Broadcast;
use App\Services\ManifestBuilder;
use App\Support\LayoutMath;
use Illuminate\Support\Facades\DB;

class CustomLayoutTest extends FeatureTestCase
{
    private function payload(array $over = []): array
    {
        return array_merge([
            'layout_mode' => 'custom', 'screen_preset' => '480x800', 'focus_mode' => 'none',
            'zones' => [
                ['id' => 0, 'name' => 'Main', 'x' => 10, 'y' => 10, 'w' => 80, 'h' => 50, 'z' => 0, 'fit' => 'cover'],
                ['id' => 1, 'name' => 'Ticker', 'x' => 30, 'y' => 70, 'w' => 40, 'h' => 20, 'z' => 1],
            ],
        ], $over);
    }

    private function save(array $s, array $payload)
    {
        return $this->actingAs($s['owner'])->putJson(route('broadcasts.screen', $s['b']), $payload);
    }

    public function test_save_and_load_custom_zones(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        $payload = $this->payload(['focus_mode' => 'fit', 'focus_zone' => 1]);
        $payload['zones'][0]['loopback'] = [$s['pl']->id];
        $this->save($s, $payload)->assertOk()->assertJson(['saved' => true]);

        $b = $s['b']->fresh();
        $this->assertSame('custom', $b->layout_mode);
        $this->assertSame([480, 800], [$b->screen_width, $b->screen_height]);
        $this->assertCount(2, $b->custom_zones);
        $this->assertSame('fit', $b->focus_mode);
        $this->assertSame(1, (int) $b->focus_zone);
        $this->assertSame(2, (int) $b->version, 'a playing broadcast is bumped');
        $this->assertTrue(DB::table('broadcast_zone_playlists')->where(['broadcast_id' => $b->id, 'zone' => 100, 'playlist_id' => $s['pl']->id])->exists());

        $page = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$b, 'tab' => 'content']))->assertOk();
        $ed = $page->viewData('editor');
        $this->assertSame('custom', $ed['mode']);
        $this->assertSame('Main', $ed['customZones'][0]['name']);
        $this->assertSame([$s['pl']->id], $ed['customZones'][0]['loopback']);
    }

    public function test_preset_content_is_kept_when_switching_modes(): void
    {
        $s = $this->scenario();
        $this->save($s, $this->payload())->assertOk();
        $this->save($s, ['layout_mode' => 'preset', 'screen_preset' => '1920x1080'])->assertOk();
        $this->assertSame(1, DB::table('broadcast_zone_playlists')->where('broadcast_id', $s['b']->id)->where('zone', 0)->count());
        $this->assertSame('preset', $s['b']->fresh()->layout_mode);
    }

    public function test_validation(): void
    {
        $s = $this->scenario();
        $bad = [
            'bad mode' => ['layout_mode' => 'free'],
            'bad preset' => ['screen_preset' => '1x1'],
            'width too small' => ['screen_preset' => 'custom', 'screen_width' => 100, 'screen_height' => 800],
            'height too big' => ['screen_preset' => 'custom', 'screen_width' => 800, 'screen_height' => 9000],
            'custom size missing' => ['screen_preset' => 'custom'],
            'no boxes' => ['zones' => []],
            'x+w over 100' => ['zones' => [['id' => 0, 'name' => 'A', 'x' => 60, 'y' => 0, 'w' => 50, 'h' => 50]]],
            'y+h over 100' => ['zones' => [['id' => 0, 'name' => 'A', 'x' => 0, 'y' => 60, 'w' => 50, 'h' => 50]]],
            'too narrow' => ['zones' => [['id' => 0, 'name' => 'A', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 50]]],
            'negative x' => ['zones' => [['id' => 0, 'name' => 'A', 'x' => -1, 'y' => 0, 'w' => 50, 'h' => 50]]],
            'blank name' => ['zones' => [['id' => 0, 'name' => '', 'x' => 0, 'y' => 0, 'w' => 50, 'h' => 50]]],
            'html name' => ['zones' => [['id' => 0, 'name' => '<b>x</b>', 'x' => 0, 'y' => 0, 'w' => 50, 'h' => 50]]],
            'duplicate ids' => ['zones' => [['id' => 0, 'name' => 'A', 'x' => 0, 'y' => 0, 'w' => 50, 'h' => 50], ['id' => 0, 'name' => 'B', 'x' => 0, 'y' => 0, 'w' => 50, 'h' => 50]]],
            'bad fit' => ['zones' => [['id' => 0, 'name' => 'A', 'x' => 0, 'y' => 0, 'w' => 50, 'h' => 50, 'fit' => 'zoom']]],
            'bad focus mode' => ['focus_mode' => 'zoom'],
            'focus on missing box' => ['focus_mode' => 'fit', 'focus_zone' => 9],
        ];
        foreach ($bad as $label => $over) {
            $this->save($s, $this->payload($over))->assertStatus(422, $label);
        }
        $this->assertSame('preset', $s['b']->fresh()->layout_mode, 'nothing saved after failures');
    }

    public function test_max_zones(): void
    {
        $s = $this->scenario();
        $zones = [];
        for ($i = 0; $i < 13; $i++) {
            $zones[] = ['id' => $i, 'name' => 'Z'.$i, 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10];
        }
        $this->save($s, $this->payload(['zones' => $zones]))->assertStatus(422);
        $this->save($s, $this->payload(['zones' => array_slice($zones, 0, 12)]))->assertOk();
    }

    public function test_playlist_must_belong_to_the_account_and_match_its_list(): void
    {
        $s = $this->scenario();
        $other = $this->owner();
        $foreign = $this->playlist($other, 'loopback', ['name' => 'Not mine']);
        $p = $this->payload();
        $p['zones'][0]['loopback'] = [$foreign->id];
        $this->save($s, $p)->assertStatus(422);
        $p['zones'][0]['loopback'] = [];
        $p['zones'][0]['advertising'] = [$s['pl']->id]; // a loopback playlist in the advertising list
        $this->save($s, $p)->assertStatus(422);
    }

    public function test_authorization_and_account_scoping(): void
    {
        $s = $this->scenario();
        $this->putJson(route('broadcasts.screen', $s['b']), $this->payload())->assertStatus(401);
        $other = $this->owner();
        $this->actingAs($other)->putJson(route('broadcasts.screen', $s['b']), $this->payload())->assertStatus(404);
        $this->assertSame('preset', $s['b']->fresh()->layout_mode);
    }

    public function test_manifest_for_custom_layout(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        $payload = $this->payload(['focus_mode' => 'center', 'focus_zone' => 0]);
        $payload['zones'][1]['advertising'] = [];
        $payload['zones'][0]['loopback'] = [$s['pl']->id];
        $this->save($s, $payload)->assertOk();

        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertSame('custom', $r->json('broadcast.layout'));
        $this->assertSame('custom', $r->json('broadcast.layout_mode'));
        $this->assertSame(['width' => 480, 'height' => 800], $r->json('broadcast.screen'));
        $this->assertSame(['zone' => 0, 'mode' => 'center'], $r->json('broadcast.focus'));
        $z0 = $r->json('broadcast.zones.0');
        $this->assertSame(0, $z0['index']);
        $this->assertEquals([10, 10, 80, 50], $z0['rect']);
        $this->assertEquals([10, 10, 80, 50], [$z0['x'], $z0['y'], $z0['w'], $z0['h']]);
        $this->assertSame('cover', $z0['fit']);
        $this->assertCount(1, $z0['loopback']);
        $this->assertSame('contain', $r->json('broadcast.zones.1.fit'));
        $this->assertSame(1, $r->json('broadcast.zones.1.z'));
    }

    public function test_manifest_for_preset_keeps_shape_and_adds_percent_fields(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 1, 'layout' => 'main_bottom']);
        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertSame('main_bottom', $r->json('broadcast.layout'));
        $this->assertSame('preset', $r->json('broadcast.layout_mode'));
        $this->assertSame(['width' => 1920, 'height' => 1080], $r->json('broadcast.screen'));
        $this->assertSame(['zone' => null, 'mode' => 'none'], $r->json('broadcast.focus'));
        $z = $r->json('broadcast.zones');
        $this->assertCount(2, $z);
        $this->assertEquals([0, 0, 100, 80], $z[0]['rect']);
        $this->assertEquals([0, 80, 100, 20], [$z[1]['x'], $z[1]['y'], $z[1]['w'], $z[1]['h']]);
        $this->assertCount(1, $z[0]['loopback']);
    }

    public function test_manifest_version_changes_with_the_layout(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        $before = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->json('version');
        $this->save($s, $this->payload())->assertOk();
        $custom = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->json('version');
        $p = $this->payload();
        $p['zones'][0]['x'] = 11;
        $this->save($s, $p)->assertOk();
        $moved = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->json('version');
        $this->assertCount(3, array_unique([$before, $custom, $moved]));
    }

    public function test_changing_preset_layout_keeps_custom_content(): void
    {
        $s = $this->scenario();
        $p = $this->payload();
        $p['zones'][0]['loopback'] = [$s['pl']->id];
        $this->save($s, $p)->assertOk();
        $this->actingAs($s['owner'])->put(route('broadcasts.layout', $s['b']), ['layout' => 'full'])->assertRedirect();
        $this->assertTrue(DB::table('broadcast_zone_playlists')->where('broadcast_id', $s['b']->id)->where('zone', 100)->exists());
    }

    public function test_editor_view_renders_mount_and_scripts(): void
    {
        $s = $this->scenario();
        $html = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'content']))->assertOk()->getContent();
        $this->assertStringContainsString('id="layout-editor"', $html);
        $this->assertStringContainsString('id="le-canvas"', $html);
        $this->assertMatchesRegularExpression('#js/layout-math\.js\?v=[^"]+#', $html);
        $this->assertMatchesRegularExpression('#js/layout-editor\.js\?v=[^"]+#', $html);
        $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'status']))->assertDontSee('layout-editor.js', false);
    }

    public function test_layout_math_focus(): void
    {
        $zone = ['x' => 30.0, 'y' => 30.0, 'w' => 40.0, 'h' => 40.0];
        $fit = LayoutMath::focusTransform(1920, 1080, $zone, 480, 800, 'fit');
        $this->assertEqualsWithDelta(0.625, $fit['s'], 1e-9);
        $p = LayoutMath::placeZone($zone, 1920, 1080, $fit);
        $this->assertEqualsWithDelta(480, $p['w'], 1e-6);
        $this->assertEqualsWithDelta(0, $p['x'], 1e-6);
        $this->assertEqualsWithDelta(265, $p['y'], 1e-6);

        $center = LayoutMath::focusTransform(1920, 1080, $zone, 480, 800, 'center');
        $this->assertEqualsWithDelta(800 / 1080, $center['s'], 1e-9);
        $p = LayoutMath::placeZone($zone, 1920, 1080, $center);
        $this->assertEqualsWithDelta(240, $p['x'] + $p['w'] / 2, 1e-6);
        $this->assertEqualsWithDelta(400, $p['y'] + $p['h'] / 2, 1e-6);

        $none = LayoutMath::focusTransform(1920, 1080, $zone, 960, 540, 'none');
        $this->assertEqualsWithDelta(0.5, $none['sx'], 1e-9);
        $this->assertEqualsWithDelta(0.5, $none['sy'], 1e-9);
        // a zone missing from the layout falls back to the whole screen
        $this->assertSame('none', LayoutMath::focusTransform(1920, 1080, null, 960, 540, 'fit')['mode']);
        // wide design on a tall display, off-centre zone
        $z2 = ['x' => 0.0, 'y' => 0.0, 'w' => 20.0, 'h' => 20.0];
        $t = LayoutMath::focusTransform(1000, 1000, $z2, 300, 200, 'fit');
        $p = LayoutMath::placeZone($z2, 1000, 1000, $t);
        $this->assertEqualsWithDelta(150, $p['x'] + $p['w'] / 2, 1e-6);
        $this->assertEqualsWithDelta(100, $p['y'] + $p['h'] / 2, 1e-6);
    }

    public function test_preset_rects_become_percentages(): void
    {
        foreach (config('signage.layouts') as $key => $l) {
            foreach ($l['zones'] as $r) {
                $p = LayoutMath::presetRect($r);
                $this->assertEqualsWithDelta($r[0] + $r[2], $p['x'] + $p['w'], 1e-9, $key);
                $this->assertLessThanOrEqual(100.0001, $p['x'] + $p['w'], $key);
                $this->assertLessThanOrEqual(100.0001, $p['y'] + $p['h'], $key);
            }
        }
        $b = new Broadcast(['layout' => 'two_cols', 'layout_mode' => 'preset']);
        $defs = app(ManifestBuilder::class)->zoneDefs($b);
        $this->assertCount(2, $defs);
        $this->assertSame(['x' => 50.0, 'w' => 50.0], ['x' => $defs[1]['x'], 'w' => $defs[1]['w']]);
    }

    public function test_js_math_selftest(): void
    {
        $node = trim((string) @shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node is not installed.');
        }
        $first = strtok($node, "\r\n");
        $out = [];
        exec('"'.$first.'" '.escapeshellarg(base_path('tests/js/layout-math.test.cjs')).' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertStringContainsString('all checks passed', implode("\n", $out));
    }
}

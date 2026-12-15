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
        $this->assertSame(['width' => 480, 'height' => 800, 'orientation' => 'landscape'], $r->json('broadcast.screen'));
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
        $this->assertSame(['width' => 1920, 'height' => 1080, 'orientation' => 'landscape'], $r->json('broadcast.screen'));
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

    public function test_selected_box_panel_explains_why_the_tools_are_off_in_preset_mode(): void
    {
        $s = $this->scenario();
        $html = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'content']))->assertOk()->getContent();
        $this->assertStringContainsString('id="le-fixed-note"', $html);
        $js = file_get_contents(public_path('js/layout-editor.js'));
        $this->assertStringContainsString('Preset boxes are fixed. Switch to Custom layout to move, align or reorder boxes.', $js);
        $this->assertStringContainsString("b.title = why", $js, 'each disabled tool shows the reason on hover');
        // behaviour is unchanged: the tools are still disabled unless the layout is custom and editable
        $this->assertStringContainsString("['le-front', 'le-back', 'le-del'].forEach(function (i) { \$(i).disabled = !custom; });", $js);
    }

    public function test_editor_has_the_boxes_table_and_a_preview_only_playlist_panel(): void
    {
        $s = $this->scenario();
        $html = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'content']))->assertOk()->getContent();
        $this->assertStringContainsString('id="le-rows"', $html);
        $this->assertStringContainsString('Boxes and playlists', $html);
        $this->assertStringContainsString('<h3>Preview playlists</h3>', $html);
        $this->assertStringContainsString('Drag to preview only. Choose playlists in the table below.', $html);
        $this->assertStringContainsString('id="le-clear-pv"', $html);
        $this->assertStringNotContainsString('le-add-pl', $html, 'the inspector no longer assigns content');
    }

    /** The drag and drop preview aid lives in memory only: it must not call the server or touch the assignment. */
    public function test_preview_code_has_no_save_path(): void
    {
        $js = file_get_contents(public_path('js/layout-editor.js'));
        $start = strpos($js, '/* ---------- preview playlists');
        $end = strpos($js, '/* ---------- start ----------');
        $this->assertNotFalse($start);
        $block = substr($js, $start, $end - $start);
        foreach (['fetch(', 'XMLHttpRequest', 'saveUrl', '.push(', 'commit(', 'st.zones', 'setAssigned'] as $needle) {
            $this->assertStringNotContainsString($needle, $block, "preview code must not use $needle");
        }
        // it may read the real assignment (for the label) but never write it
        $this->assertDoesNotMatchRegularExpression('/\\.(loopback|advertising)\\s*=[^=]/', $block);
        // the drop handler only starts a preview
        $this->assertMatchesRegularExpression('/data\.type === \'playlist\'.*?setPreview\(/s', $js);
        $this->assertStringNotContainsString('addContent', $js);
    }

    private function zoneRows(Broadcast $b): array
    {
        return DB::table('broadcast_zone_playlists')->where('broadcast_id', $b->id)->orderBy('zone')->orderBy('position')->get(['zone', 'playlist_id'])->map(fn ($r) => [$r->zone, $r->playlist_id])->all();
    }

    private function manifestZones(array $s): array
    {
        return $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk()->json('broadcast.zones');
    }

    public function test_single_box_with_id_zero_keeps_loopback_and_advertising_in_the_manifest(): void
    {
        $s = $this->scenario();
        $ad = $this->playlist($s['owner'], 'advertising', ['name' => 'Promo']);
        $this->urlTrack($ad, ['name' => 'Offer', 'interval_min' => 5]);
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        // the exact browser payload for one full-height box with manual alignment
        $this->save($s, [
            'reference_width' => 1920, 'reference_height' => 1080,
            'layout_mode' => 'custom', 'screen_preset' => 'custom', 'screen_width' => 400, 'screen_height' => 900,
            'focus_mode' => 'none', 'focus_zone' => null,
            'zones' => [[
                'id' => 0, 'name' => 'Box 1', 'x' => 35.115, 'y' => 0, 'w' => 29.77, 'h' => 100, 'z' => 0, 'fit' => 'contain',
                'loopback' => [$s['pl']->id], 'advertising' => [$ad->id],
                'align' => ['enabled' => true, 'zoom' => 1, 'cx' => 61.016, 'cy' => 50],
            ]],
        ])->assertOk();

        $this->assertSame([[0, $s['pl']->id], [Broadcast::CUSTOM_ZONE_OFFSET, $s['pl']->id], [Broadcast::CUSTOM_ZONE_OFFSET, $ad->id]], $this->zoneRows($s['b']));
        $z = $this->manifestZones($s);
        $this->assertCount(1, $z);
        $this->assertSame($s['pl']->id, $z[0]['loopback'][0]['id']);
        $this->assertCount(2, $z[0]['loopback'][0]['tracks']);
        $this->assertSame($ad->id, $z[0]['advertising'][0]['id']);
        $this->assertSame(['enabled' => true, 'zoom' => 1, 'cx' => 61.016, 'cy' => 50], $z[0]['align']);
    }

    public function test_non_contiguous_box_ids_each_get_their_own_playlists(): void
    {
        $s = $this->scenario();
        $a = $this->playlist($s['owner'], 'loopback', ['name' => 'A']);
        $this->urlTrack($a, ['name' => 'A1']);
        $b = $this->playlist($s['owner'], 'loopback', ['name' => 'B']);
        $this->urlTrack($b, ['name' => 'B1']);
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        $p = $this->payload(['zones' => [
            ['id' => 2, 'name' => 'Two', 'x' => 0, 'y' => 0, 'w' => 50, 'h' => 100, 'z' => 0, 'loopback' => [$a->id]],
            ['id' => 7, 'name' => 'Seven', 'x' => 50, 'y' => 0, 'w' => 50, 'h' => 100, 'z' => 1, 'loopback' => [$b->id, $s['pl']->id]],
            ['id' => 0, 'name' => 'Zero', 'x' => 0, 'y' => 0, 'w' => 20, 'h' => 20, 'z' => 2],
        ]]);
        $this->save($s, $p)->assertOk();
        $z = collect($this->manifestZones($s))->keyBy('index');
        $this->assertSame([$a->id], collect($z[2]['loopback'])->pluck('id')->all());
        $this->assertSame([$b->id, $s['pl']->id], collect($z[7]['loopback'])->pluck('id')->all());
        $this->assertSame([], $z[0]['loopback']);
    }

    public function test_preset_to_custom_switch_ignores_stale_preset_rows_and_resave_replaces_assignments(): void
    {
        $s = $this->scenario();   // the broadcast starts as a preset with the loop playlist in zone 0
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        $this->assertSame([[0, $s['pl']->id]], $this->zoneRows($s['b']));
        $other = $this->playlist($s['owner'], 'loopback', ['name' => 'Other']);
        $this->urlTrack($other, ['name' => 'O1']);

        $p = $this->payload(['zones' => [['id' => 0, 'name' => 'Box 1', 'x' => 0, 'y' => 0, 'w' => 100, 'h' => 100, 'z' => 0, 'loopback' => [$other->id]]]]);
        $this->save($s, $p)->assertOk();
        $this->assertSame([$other->id], collect($this->manifestZones($s)[0]['loopback'])->pluck('id')->all());
        $before = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->json('version');

        // saving the same thing again replaces, never duplicates
        $this->save($s, $p)->assertOk();
        $this->assertSame([[0, $s['pl']->id], [Broadcast::CUSTOM_ZONE_OFFSET, $other->id]], $this->zoneRows($s['b']));
        $this->assertSame($before, $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->json('version'));

        // changing the assignment changes the manifest version, so devices refetch
        $p['zones'][0]['loopback'] = [$s['pl']->id];
        $this->save($s, $p)->assertOk();
        $this->assertNotSame($before, $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->json('version'));

        // the page shows the saved playlist in the table data
        $html = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'content']))->assertOk()->getContent();
        $this->assertStringContainsString('"loopback":['.$s['pl']->id.']', $html);
    }

    public function test_choosing_a_playlist_in_the_table_assigns_it_and_saving_warns_about_empty_boxes(): void
    {
        $js = file_get_contents(public_path('js/layout-editor.js'));
        $this->assertMatchesRegularExpression("/sel\\.addEventListener\\('change'.*?setAssigned\\(z, p\\.kind/s", $js);
        $this->assertStringContainsString('No playlist in: ', $js);
        $this->assertStringContainsString('Preview only. Choose the playlist in the table to play it.', $js);
    }

    public function test_switching_alignment_on_without_dragging_saves_enabled_with_defaults_and_reaches_the_player(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        // browser payload: one centred box, alignment switched on and never touched
        $payload = [
            'reference_width' => 1920, 'reference_height' => 1080, 'layout_mode' => 'custom', 'screen_preset' => 'custom',
            'screen_width' => 400, 'screen_height' => 900, 'focus_mode' => 'none', 'focus_zone' => null,
            'zones' => [['id' => 0, 'name' => 'Box 1', 'x' => 36.5, 'y' => 0, 'w' => 27, 'h' => 100, 'z' => 0, 'fit' => 'contain',
                'loopback' => [$s['pl']->id], 'advertising' => [], 'align' => ['enabled' => true, 'zoom' => 1, 'cx' => 50, 'cy' => 50]]],
        ];
        $this->save($s, $payload)->assertOk();
        $this->assertSame(['enabled' => true, 'zoom' => 1, 'cx' => 50, 'cy' => 50], $s['b']->fresh()->custom_zones[0]['align']);
        $z = $this->manifestZones($s)[0];
        $this->assertSame(['enabled' => true, 'zoom' => 1, 'cx' => 50, 'cy' => 50], $z['align']);
        $this->assertSame('contain', $z['fit'], 'fit is sent unchanged; players ignore it while align.enabled');

        // reload: the editor gets the same state the manifest sends
        $html = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'content']))->assertOk()->getContent();
        $this->assertStringContainsString('"align":{"enabled":true,"zoom":1,"cx":50,"cy":50}', $html);

        // switching it off saves false
        $payload['zones'][0]['align']['enabled'] = false;
        $this->save($s, $payload)->assertOk();
        $this->assertFalse($this->manifestZones($s)[0]['align']['enabled']);

        // a payload without align at all means off, never an error
        unset($payload['zones'][0]['align']);
        $this->save($s, $payload)->assertOk();
        $this->assertFalse($this->manifestZones($s)[0]['align']['enabled']);
    }

    public function test_alignment_is_per_box_and_the_editor_switches_share_one_field(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        $p = $this->payload(['zones' => [
            ['id' => 0, 'name' => 'A', 'x' => 0, 'y' => 0, 'w' => 50, 'h' => 100, 'z' => 0, 'align' => ['enabled' => true, 'zoom' => 2, 'cx' => 30, 'cy' => 50]],
            ['id' => 1, 'name' => 'B', 'x' => 50, 'y' => 0, 'w' => 50, 'h' => 100, 'z' => 1],
        ]]);
        $this->save($s, $p)->assertOk();
        $z = $this->manifestZones($s);
        $this->assertTrue($z[0]['align']['enabled']);
        $this->assertFalse($z[1]['align']['enabled']);

        $js = file_get_contents(public_path('js/layout-editor.js'));
        $this->assertStringContainsString("setAlignEnabled(z, ca.checked)", $js);                    // table column
        $this->assertStringContainsString("setAlignEnabled(z, \$('le-az-on').checked)", $js);       // inspector switch
        $this->assertStringContainsString("ensureAlign(q).enabled = on", $js);                       // bulk switch in the bar
        $this->assertStringContainsString('Alignment on: ', $js);
        $this->assertStringContainsString('Unsaved changes.', $js);
        $html = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'content']))->assertOk()->getContent();
        $this->assertStringContainsString('Align content in this box', $html);
        $this->assertStringContainsString('Align content in all boxes', $html);
    }

    public function test_assigning_by_table_fields_reaches_the_manifest(): void
    {
        $s = $this->scenario();
        $ad = $this->playlist($s['owner'], 'advertising', ['name' => 'Promo']);
        $this->urlTrack($ad, ['name' => 'Offer', 'interval_min' => 5]);
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        $p = $this->payload();
        $p['zones'][0]['loopback'] = [$s['pl']->id];     // what the table's Playlists cell sends
        $p['zones'][1]['advertising'] = [$ad->id];
        $this->save($s, $p)->assertOk();

        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertSame($s['pl']->id, $r->json('broadcast.zones.0.loopback.0.id'));
        $this->assertCount(2, $r->json('broadcast.zones.0.loopback.0.tracks'));
        $this->assertSame([], $r->json('broadcast.zones.0.advertising'));
        $this->assertSame($ad->id, $r->json('broadcast.zones.1.advertising.0.id'));
        $this->assertSame('Offer', $r->json('broadcast.zones.1.advertising.0.tracks.0.name'));
        $this->assertSame([], $r->json('broadcast.zones.1.loopback'));

        // clearing a cell ("None") removes the assignment
        $p['zones'][0]['loopback'] = [];
        $this->save($s, $p)->assertOk();
        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertSame([], $r->json('broadcast.zones.0.loopback'));

        // an old saved layout (no loopback/advertising keys at all) still loads
        $s['b']->update(['custom_zones' => [['id' => 0, 'name' => 'Old', 'x' => 0, 'y' => 0, 'w' => 100, 'h' => 100]]]);
        $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'content']))->assertOk();
    }

    public function test_manual_alignment_is_validated_saved_and_sent_to_the_player(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        $p = $this->payload(['screen_preset' => 'custom', 'screen_width' => 400, 'screen_height' => 900, 'reference_width' => 1280, 'reference_height' => 720]);
        $p['zones'] = [['id' => 0, 'name' => 'Video', 'x' => 0, 'y' => 0, 'w' => 100, 'h' => 100, 'align' => ['enabled' => true, 'zoom' => 2.5, 'cx' => 30, 'cy' => 60]]];
        $this->save($s, $p)->assertOk();

        $b = $s['b']->fresh();
        $this->assertSame([1280, 720], [$b->reference_width, $b->reference_height]);
        $this->assertTrue($b->custom_zones[0]['align']['enabled']);
        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertEquals(['enabled' => true, 'zoom' => 2.5, 'cx' => 30, 'cy' => 60], $r->json('broadcast.zones.0.align'));

        // the editor gets the saved alignment back
        $ed = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$b, 'tab' => 'content']))->viewData('editor');
        $this->assertEquals(2.5, $ed['customZones'][0]['align']['zoom']);
        $this->assertSame(1280, $ed['refW']);

        // ranges and types
        foreach ([['zoom' => 0.5], ['zoom' => 9], ['cx' => -1], ['cx' => 101], ['cy' => 120], ['enabled' => 'maybe'], ['zoom' => 'big']] as $bad) {
            $q = $p;
            $q['zones'][0]['align'] = array_merge($p['zones'][0]['align'], $bad);
            $this->save($s, $q)->assertStatus(422);
        }
        $q = $p;
        $q['reference_width'] = 50;
        $this->save($s, $q)->assertStatus(422);
    }

    public function test_layouts_without_alignment_load_and_play_with_it_disabled(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 1, 'layout_mode' => 'custom', 'custom_zones' => [['id' => 0, 'name' => 'Old', 'x' => 0, 'y' => 0, 'w' => 100, 'h' => 100]]]);
        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertEquals(['enabled' => false, 'zoom' => 1, 'cx' => 50, 'cy' => 50], $r->json('broadcast.zones.0.align'));
        // presets carry a disabled alignment too
        $s['b']->update(['layout_mode' => 'preset', 'layout' => 'full']);
        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertFalse($r->json('broadcast.zones.0.align.enabled'));
        $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'content']))->assertOk();
    }

    public function test_alignment_maths_vectors(): void
    {
        // 1920x1080 content in a 400x900 zone
        $a = LayoutMath::alignRects(1920, 1080, 400, 900, ['zoom' => 1, 'cx' => 50, 'cy' => 50]);
        $this->assertEqualsWithDelta(0.83333, $a['scale'], 1e-4);
        $this->assertEqualsWithDelta(1600, $a['draw']['w'], 1e-6);
        $this->assertEqualsWithDelta(900, $a['draw']['h'], 1e-6);
        $this->assertEqualsWithDelta(-600, $a['draw']['x'], 1e-6);
        $this->assertEqualsWithDelta(720, $a['source']['x'], 1e-6);
        $this->assertEqualsWithDelta(480, $a['source']['w'], 1e-6);
        $this->assertEqualsWithDelta(1080, $a['source']['h'], 1e-6);

        $left = LayoutMath::alignRects(1920, 1080, 400, 900, ['zoom' => 1, 'cx' => 0, 'cy' => 50]);
        $this->assertEqualsWithDelta(0, $left['draw']['x'], 1e-6);
        $this->assertEqualsWithDelta(12.5, $left['cx'], 1e-6, 'cx is clamped so the content covers the zone');
        $right = LayoutMath::alignRects(1920, 1080, 400, 900, ['zoom' => 1, 'cx' => 100, 'cy' => 50]);
        $this->assertEqualsWithDelta(1440, $right['source']['x'], 1e-6);
        $this->assertEqualsWithDelta(87.5, $right['cx'], 1e-6);

        $z2 = LayoutMath::alignRects(1920, 1080, 400, 900, ['zoom' => 2, 'cx' => 50, 'cy' => 50]);
        $this->assertEqualsWithDelta(3200, $z2['draw']['w'], 1e-6);
        $this->assertEqualsWithDelta(-1400, $z2['draw']['x'], 1e-6);
        $this->assertEqualsWithDelta(-450, $z2['draw']['y'], 1e-6);
        $this->assertEqualsWithDelta(840, $z2['source']['x'], 1e-6);
        $this->assertEqualsWithDelta(270, $z2['source']['y'], 1e-6);
        $this->assertEqualsWithDelta(240, $z2['source']['w'], 1e-6);
        $this->assertEqualsWithDelta(540, $z2['source']['h'], 1e-6);

        $this->assertEqualsWithDelta(8, LayoutMath::alignRects(1920, 1080, 400, 900, ['zoom' => 20])['zoom'], 1e-9);
        $this->assertEqualsWithDelta(1, LayoutMath::alignRects(1920, 1080, 400, 900, ['zoom' => 0.2])['zoom'], 1e-9);

        // 4:3 picture in a wide zone covers by width and pans vertically; the same percentages work for any size
        $top = LayoutMath::alignRects(1600, 1200, 1000, 400, ['zoom' => 1, 'cx' => 50, 'cy' => 0]);
        $this->assertEqualsWithDelta(0, $top['draw']['y'], 1e-6);
        $this->assertEqualsWithDelta(640, $top['source']['h'], 1e-6);
        $bottom = LayoutMath::alignRects(1600, 1200, 1000, 400, ['zoom' => 1, 'cx' => 50, 'cy' => 100]);
        $this->assertEqualsWithDelta(560, $bottom['source']['y'], 1e-6);
        // same percentages, another content size (mixed playlist): 1280x720 video, still covers
        $mixed = LayoutMath::alignRects(1280, 720, 400, 900, ['zoom' => 1, 'cx' => 50, 'cy' => 50]);
        $this->assertEqualsWithDelta(1600, $mixed['draw']['w'], 1e-6);
        $this->assertEqualsWithDelta(320, $mixed['source']['w'], 1e-6);

        $this->assertEqualsWithDelta(1.0, LayoutMath::fitWidthZoom(1920, 1080, 400, 900), 1e-9);
    }

    public function test_editor_has_the_manual_alignment_controls(): void
    {
        $s = $this->scenario();
        $html = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'content']))->assertOk()->getContent();
        foreach (['id="le-align-toggle"', 'id="le-align-panel"', 'id="le-az-zoom"', 'id="le-az-reset"', 'id="le-az-center"', 'id="le-az-fitw"', 'id="le-az-cx"', 'id="le-az-cy"', 'id="le-ref-size"', 'Manual alignment'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
    }

    public function test_alignment_panel_has_a_real_preview_source_video_and_player_controls(): void
    {
        $s = $this->scenario();
        $file = $this->mediaFile($s['owner'], ['name' => 'clip.mp4']);
        $html = $this->actingAs($s['owner'])->get(route('broadcasts.show', [$s['b'], 'tab' => 'content']))->assertOk()->getContent();
        foreach (['id="le-az-source"', 'id="le-az-filter"', '<video id="le-az-video"', 'id="le-az-img"', 'id="le-az-play"', 'id="le-az-pause"', 'id="le-az-scrub"', 'id="le-az-time"', 'id="le-az-err"', 'id="le-ref-wrap"'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringContainsString('muted loop playsinline', $html);
        $this->assertStringContainsString(route('files.preview', $file->id, false), str_replace('\\/', '/', $html), 'account files are offered as preview sources');

        $js = file_get_contents(public_path('js/layout-editor.js'));
        foreach (['videoWidth', 'videoHeight', 'naturalWidth', 'naturalHeight', 'loadedmetadata', 'sessionStorage'] as $needle) {
            $this->assertStringContainsString($needle, $js, $needle);
        }
        $this->assertStringNotContainsString('le-az-save', $js);
    }

    public function test_preview_url_supports_range_for_own_files_and_hides_other_accounts(): void
    {
        $s = $this->scenario();
        $file = $this->mediaFile($s['owner'], ['name' => 'clip.mp4']);
        $bytes = $this->mp4Bytes();
        $r = $this->actingAs($s['owner'])->get(route('files.preview', $file->id), ['Range' => 'bytes=0-9'])->assertStatus(206);
        $this->assertSame('bytes', $r->headers->get('Accept-Ranges'));
        $this->assertSame('bytes 0-9/'.strlen($bytes), $r->headers->get('Content-Range'));
        $this->assertSame('video/mp4', $r->headers->get('Content-Type'));

        $other = $this->owner();
        $this->actingAs($other)->get(route('files.preview', $file->id))->assertNotFound();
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

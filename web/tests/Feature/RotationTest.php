<?php

namespace Tests\Feature;

class RotationTest extends FeatureTestCase
{
    private function save(array $s, array $payload)
    {
        return $this->actingAs($s['owner'])->putJson(route('broadcasts.screen', $s['b']), $payload);
    }

    public function test_boxes_are_upright_by_default(): void
    {
        $s = $this->scenario();
        $this->assertNull($s['b']->fresh()->preset_rotations);
    }

    public function test_a_preset_box_can_be_turned_and_the_manifest_sends_it(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        $this->save($s, ['layout_mode' => 'preset', 'screen_preset' => '1920x1080', 'preset_rotations' => ['0' => 90]])->assertOk();
        $this->assertSame(['0' => 90], $s['b']->fresh()->preset_rotations);

        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertSame(90, $r->json('broadcast.zones.0.rotate'));
    }

    public function test_turning_a_preset_box_back_to_zero_removes_it(): void
    {
        $s = $this->scenario();
        $this->save($s, ['layout_mode' => 'preset', 'screen_preset' => '1920x1080', 'preset_rotations' => ['0' => 270]])->assertOk();
        $this->save($s, ['layout_mode' => 'preset', 'screen_preset' => '1920x1080', 'preset_rotations' => ['0' => 0]])->assertOk();
        $this->assertSame([], $s['b']->fresh()->preset_rotations);
    }

    public function test_rotation_outside_the_four_quarter_turns_is_rejected(): void
    {
        $s = $this->scenario();
        $this->save($s, ['layout_mode' => 'preset', 'screen_preset' => '1920x1080', 'preset_rotations' => ['0' => 45]])->assertStatus(422);
        $this->assertNull($s['b']->fresh()->preset_rotations);
    }

    public function test_a_custom_box_keeps_its_rotation(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        $this->save($s, [
            'layout_mode' => 'custom', 'screen_preset' => '480x800', 'focus_mode' => 'none',
            'zones' => [['id' => 0, 'name' => 'Main', 'x' => 10, 'y' => 10, 'w' => 80, 'h' => 50, 'z' => 0, 'fit' => 'contain', 'rotate' => 270, 'loopback' => [$s['pl']->id]]],
        ])->assertOk();

        $this->assertSame(270, $s['b']->fresh()->custom_zones[0]['rotate']);
        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertSame(270, $r->json('broadcast.zones.0.rotate'));
    }

    public function test_a_custom_box_with_a_bad_rotation_is_rejected(): void
    {
        $s = $this->scenario();
        $this->save($s, [
            'layout_mode' => 'custom', 'screen_preset' => '480x800', 'focus_mode' => 'none',
            'zones' => [['id' => 0, 'name' => 'Main', 'x' => 10, 'y' => 10, 'w' => 80, 'h' => 50, 'z' => 0, 'rotate' => 91]],
        ])->assertStatus(422);
    }
}

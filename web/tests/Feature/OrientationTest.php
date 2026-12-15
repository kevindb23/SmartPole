<?php

namespace Tests\Feature;

class OrientationTest extends FeatureTestCase
{
    private function save(array $s, array $payload)
    {
        return $this->actingAs($s['owner'])->putJson(route('broadcasts.screen', $s['b']), $payload);
    }

    public function test_landscape_is_the_default(): void
    {
        $s = $this->scenario();
        $this->assertSame('landscape', $s['b']->fresh()->orientation);
    }

    public function test_portrait_preset_is_stored_tall(): void
    {
        $s = $this->scenario();
        $this->save($s, ['layout_mode' => 'preset', 'screen_preset' => '1920x1080', 'orientation' => 'portrait'])->assertOk();
        $b = $s['b']->fresh();
        $this->assertSame('portrait', $b->orientation);
        $this->assertSame([1080, 1920], [$b->screen_width, $b->screen_height]);
    }

    public function test_landscape_preset_is_wide_even_if_a_tall_one_was_picked(): void
    {
        $s = $this->scenario();
        $this->save($s, ['layout_mode' => 'preset', 'screen_preset' => '480x800', 'orientation' => 'landscape'])->assertOk();
        $b = $s['b']->fresh();
        $this->assertSame([800, 480], [$b->screen_width, $b->screen_height]);
    }

    public function test_custom_size_keeps_the_numbers_entered(): void
    {
        $s = $this->scenario();
        $this->save($s, ['layout_mode' => 'preset', 'screen_preset' => 'custom', 'screen_width' => 400, 'screen_height' => 900, 'orientation' => 'portrait'])->assertOk();
        $this->assertSame([400, 900], [$s['b']->fresh()->screen_width, $s['b']->fresh()->screen_height]);
        $this->assertSame('portrait', $s['b']->fresh()->orientation);
    }

    public function test_a_save_without_orientation_keeps_the_current_one(): void
    {
        $s = $this->scenario();
        $this->save($s, ['layout_mode' => 'preset', 'screen_preset' => '1920x1080', 'orientation' => 'portrait'])->assertOk();
        $this->save($s, ['layout_mode' => 'preset', 'screen_preset' => '1920x1080'])->assertOk();
        $this->assertSame('portrait', $s['b']->fresh()->orientation);
        $this->assertSame([1080, 1920], [$s['b']->fresh()->screen_width, $s['b']->fresh()->screen_height]);
    }

    public function test_unknown_orientation_is_rejected(): void
    {
        $s = $this->scenario();
        $this->save($s, ['layout_mode' => 'preset', 'screen_preset' => '1920x1080', 'orientation' => 'sideways'])->assertStatus(422);
        $this->assertSame('landscape', $s['b']->fresh()->orientation);
    }

    public function test_manifest_sends_the_orientation(): void
    {
        $s = $this->scenario();
        $s['b']->update(['status' => 'playing', 'version' => 1]);
        $this->save($s, ['layout_mode' => 'preset', 'screen_preset' => '1920x1080', 'orientation' => 'portrait'])->assertOk();

        $r = $this->getJson('/api/device/manifest', $this->deviceHeaders($s['d1']))->assertOk();
        $this->assertSame(['width' => 1080, 'height' => 1920, 'orientation' => 'portrait'], $r->json('broadcast.screen'));
    }
}

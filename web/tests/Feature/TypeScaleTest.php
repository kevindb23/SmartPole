<?php

namespace Tests\Feature;

use App\Models\User;

class TypeScaleTest extends FeatureTestCase
{
    private function css(): string
    {
        return file_get_contents(public_path('css/app.css'));
    }

    public function test_type_scale_is_defined_once_as_custom_properties(): void
    {
        $css = $this->css();
        foreach (['--fs-h1: 24px', '--fs-h2: 18px', '--fs-h3: 16px', '--fs-body: 15px', '--fs-small: 13px', '--fs-table: 14px', '--fs-th: 13px', '--fs-btn: 14px', '--fs-input: 14px', '--fs-side: 15px', '--fs-head: 14px', '--fs-crumb: 13px', '--fs-stat: 28px', '--panel-pad: 20px', '--panel-gap: 16px'] as $token) {
            $this->assertStringContainsString($token, $css);
        }
    }

    public function test_sidebar_links_keep_the_same_weight_in_every_state(): void
    {
        $css = $this->css();
        preg_match_all('/(\.nav a(?:\[aria-current="page"\])?(?::hover)?(?:, \.nav a(?:\[aria-current="page"\])?(?::hover)?)*)\s*\{([^}]*)\}/', $css, $m, PREG_SET_ORDER);
        $weights = [];
        foreach ($m as $rule) {
            if (preg_match('/font-weight:\s*(\d+)/', $rule[2], $w)) {
                $weights[] = $w[1];
            }
        }
        $this->assertNotEmpty($weights);
        $this->assertSame(['400'], array_values(array_unique(array_slice($weights, -1))), 'the last sidebar rule decides');
        // the final combined rule sets one weight for default, hover and active
        $this->assertMatchesRegularExpression('/\.nav a, \.nav a:hover, \.nav a\[aria-current="page"\], \.nav a\[aria-current="page"\]:hover\s*\{[^}]*font-weight:\s*400/', $css);
        // and no later rule changes it
        $tail = substr($css, strrpos($css, '.nav a, .nav a:hover'));
        $this->assertDoesNotMatchRegularExpression('/\.nav a[^{]*\{[^}]*font-weight:\s*(?!400)\d+/', $tail);
    }

    public function test_group_titles_are_calm_sentence_case(): void
    {
        $css = $this->css();
        $tail = substr($css, strrpos($css, '.nav-label {'));
        $rule = substr($tail, 0, strpos($tail, '}'));
        $this->assertStringContainsString('text-transform: none', $rule);
        $this->assertStringContainsString('letter-spacing: 0', $rule);
        $this->assertStringContainsString('font-weight: 500', $rule);
    }

    public function test_breadcrumb_uses_a_chevron_and_never_underlines(): void
    {
        $css = $this->css();
        $this->assertDoesNotMatchRegularExpression('/\.breadcrumb[^{]*\{[^}]*text-decoration:\s*underline/', $css);
        $this->assertMatchesRegularExpression('/\.breadcrumb a, \.breadcrumb a:hover\s*\{\s*text-decoration:\s*none/', $css);
        $this->assertStringNotContainsString('content: ">"', substr($css, strrpos($css, '/* ---- Breadcrumb')));
        $admin = User::factory()->admin()->create();
        $html = $this->actingAs($admin)->get('/devices')->assertOk()->getContent();
        preg_match('#<ol class="breadcrumb">.*?</ol>#s', $html, $m);
        $this->assertStringContainsString('crumb-sep', $m[0]);
        $this->assertStringContainsString('M9 6l6 6-6 6', $m[0]);
        $this->assertStringContainsString('aria-hidden="true"', $m[0]);
        $this->assertStringNotContainsString('&gt;', $m[0]);
        $this->assertStringContainsString('aria-label="Breadcrumb"', $html);
    }

    public function test_sidebar_group_titles_are_sentence_case_in_the_markup(): void
    {
        $admin = User::factory()->admin()->create();
        $html = $this->actingAs($admin)->get('/dashboard')->assertOk()->getContent();
        foreach (['Overview', 'Content', 'Screens', 'Admin'] as $label) {
            $this->assertStringContainsString('<span class="nav-label">'.$label.'</span>', $html);
        }
    }

    public function test_panels_share_one_padding_property(): void
    {
        $css = $this->css();
        $this->assertMatchesRegularExpression('/\.panel, \.stat, \.guest \.box\s*\{\s*padding:\s*var\(--panel-pad\)/', $css);
        $this->assertStringContainsString('dialog .dlg-body { padding: var(--panel-pad); }', $css);
    }
}

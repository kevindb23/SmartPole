<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class ButtonIconTest extends TestCase
{
    public function test_every_button_in_the_views_has_an_icon(): void
    {
        $missing = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));
        foreach ($it as $f) {
            if (! $f->isFile() || ! str_ends_with($f->getFilename(), '.blade.php')) {
                continue;
            }
            foreach (preg_split('/\R/', file_get_contents($f->getPathname())) as $n => $line) {
                if (preg_match_all('/class="(?:btn|link-btn)[ "].*?(?=<\/button>|<\/a>|$)/', $line, $m)) {
                    foreach ($m[0] as $button) {
                        if (! str_contains($button, '<x-icon')) {
                            $missing[] = str_replace(resource_path('views').DIRECTORY_SEPARATOR, '', $f->getPathname()).':'.($n + 1);
                        }
                    }
                }
            }
        }
        $this->assertSame([], $missing, "Buttons without an icon (add <x-icon name=\"...\"/> as the first child):\n".implode("\n", $missing));
    }

    /**
     * Rule: every link or button inside a table cell is an action and needs an icon,
     * except plain data links whose text is a model value, i.e. the link text starts
     * with "{{" and the cell is not an actions cell (a device name linking to its page).
     */
    public function test_actions_inside_table_cells_have_icons(): void
    {
        $missing = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));
        foreach ($it as $f) {
            if (! $f->isFile() || ! str_ends_with($f->getFilename(), '.blade.php')) {
                continue;
            }
            if (str_contains($f->getPathname(), DIRECTORY_SEPARATOR.'mail'.DIRECTORY_SEPARATOR)) {
                continue; // e-mail HTML uses tables for layout, not UI actions
            }
            $src = file_get_contents($f->getPathname());
            preg_match_all('/<t[dh]\b[^>]*>.*?<\/t[dh]>/s', $src, $cells, PREG_OFFSET_CAPTURE);
            foreach ($cells[0] as [$cell, $offset]) {
                $isActionsCell = str_contains(substr($cell, 0, 80), 'actions-col');
                preg_match_all('/<(a|button)\b.*?(?<![-=])>(.{0,60})/s', $cell, $m, PREG_OFFSET_CAPTURE);
                foreach ($m[2] as $i => [$inner, $pos]) {
                    $inner = ltrim($inner);
                    if (str_starts_with($inner, '<x-icon') || str_starts_with($inner, '{{ $icon')) {
                        continue;
                    }
                    if (! $isActionsCell && str_starts_with($inner, '{{')) {
                        continue; // plain data link
                    }
                    $line = substr_count($src, "\n", 0, $offset + $pos) + 1;
                    $missing[] = str_replace(resource_path('views').DIRECTORY_SEPARATOR, '', $f->getPathname()).':'.$line;
                }
            }
        }
        $this->assertSame([], $missing, "Table actions without an icon:\n".implode("\n", $missing));
    }

    public function test_the_shared_delete_form_has_an_icon(): void
    {
        $this->assertStringContainsString('<x-icon name="trash"/>', file_get_contents(resource_path('views/partials/delete-form.blade.php')));
    }

    public function test_icon_renders_a_hidden_svg_and_nothing_for_unknown_names(): void
    {
        $html = Blade::render('<x-icon name="plus"/>');
        $this->assertStringContainsString('<svg class="btn-icon"', $html);
        $this->assertStringContainsString('aria-hidden="true"', $html);
        $this->assertStringContainsString('stroke="currentColor"', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertSame('', trim(Blade::render('<x-icon name="<script>alert(1)</script>"/>')));
        $this->assertSame('', trim(Blade::render('<x-icon name="nope"/>')));
    }
}

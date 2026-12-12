<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Guards the Vercel routing: PHP source must never be served as a static file (it downloads in the browser). */
class VercelConfigTest extends TestCase
{
    private function config(): array
    {
        return json_decode(file_get_contents(base_path('vercel.json')), true, 16, JSON_THROW_ON_ERROR);
    }

    public function test_root_and_php_paths_go_to_the_function_before_the_filesystem_handler(): void
    {
        $routes = $this->config()['routes'];
        $fsIndex = null;
        foreach ($routes as $i => $r) {
            if (($r['handle'] ?? null) === 'filesystem') {
                $fsIndex = $i;
                break;
            }
        }
        $this->assertNotNull($fsIndex);
        $before = array_slice($routes, 0, $fsIndex);
        $matches = fn (string $path) => collect($before)->contains(fn ($r) => isset($r['src']) && preg_match('#^'.$r['src'].'$#', $path) && $r['dest'] === '/api/index.php');
        $this->assertTrue($matches('/'), '/ must not fall through to a static public/index.php');
        $this->assertTrue($matches('/index.php'));
        $this->assertTrue($matches('/anything/else.php'));
    }

    public function test_public_index_php_is_not_deployed_and_entry_does_not_need_it(): void
    {
        $this->assertStringContainsString('public/index.php', file_get_contents(base_path('.vercelignore')));
        $entry = file_get_contents(base_path('api/index.php'));
        $this->assertStringNotContainsString("public/index.php';", $entry);
        $this->assertStringContainsString("bootstrap/app.php", $entry);
        $this->assertStringContainsString('handleRequest', $entry);
    }

    public function test_function_runtime_and_static_output(): void
    {
        $c = $this->config();
        $this->assertSame('vercel-php@0.7.4', $c['functions']['api/index.php']['runtime']);
        $this->assertSame('public', $c['outputDirectory']);
    }
}

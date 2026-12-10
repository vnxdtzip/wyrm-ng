<?php

namespace Tests\Feature;

use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    public function test_root_serves_the_public_site(): void
    {
        $this->withoutVite();

        // The root is now the public landing / client portal SPA, not a redirect.
        foreach (['/', '/terms', '/privacy', '/app/login', '/app/buy'] as $path) {
            $this->get($path)->assertOk()->assertSee('<div id="app"', false);
        }
    }

    public function test_panel_routes_serve_the_spa_shell(): void
    {
        $this->withoutVite();

        foreach (['/admin', '/admin/login', '/admin/devices/1', '/admin/coming-soon/firmware'] as $path) {
            $this->get($path)
                ->assertOk()
                ->assertSee('<div id="app"', false);
        }
    }
}

<?php

namespace Tests\Feature;

use Tests\TestCase;

class HomePageTest extends TestCase
{
    public function test_home_page_links_to_the_simulator_and_the_admin_panel(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee(route('simulator.show'), false)
            ->assertSee(url('/admin'), false);
    }
}

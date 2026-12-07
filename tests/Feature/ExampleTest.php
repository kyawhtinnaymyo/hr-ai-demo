<?php

namespace Tests\Feature;

use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_chat_page_loads_for_a_demo_user(): void
    {
        $this->seed(DemoSeeder::class);

        $this->get('/')->assertOk()->assertSee('HR Lite AI assistant');
    }
}

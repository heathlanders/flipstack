<?php

namespace Tests\Feature\Security;

use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WelcomePageTest extends TestCase
{
    public function test_welcome_page_does_not_expose_framework_versions(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Welcome')
                ->missing('laravelVersion')
                ->missing('phpVersion'));
    }
}

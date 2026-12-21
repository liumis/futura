<?php

namespace Tests\Feature;

use Tests\TestCase;

class LoginSignInLockTest extends TestCase
{
    public function test_admin_and_customer_login_pages_load_the_sign_in_lock_script(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('js/login-signin-lock.js', false);

        $this->get('/customer/login')
            ->assertOk()
            ->assertSee('js/login-signin-lock.js', false);
    }
}

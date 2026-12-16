<?php

namespace App\Filament\Pages\Auth;

use Filament\Auth\Pages\Login as BaseLogin;

/** Filament's own password login is replaced by the OTP login flow. */
class Login extends BaseLogin
{
    public function mount(): void
    {
        $this->redirect(route('login'), navigate: false);
    }
}

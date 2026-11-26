<?php

namespace App\Livewire\Auth;

use App\Livewire\Concerns\ThrottlesWithCountdown;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.guest')]
class VerifyEmail extends Component
{
    use ThrottlesWithCountdown;

    public bool $sent = false;

    public function resend(): void
    {
        if (Auth::user()->hasVerifiedEmail()) {
            $this->redirectRoute('home', navigate: true);

            return;
        }

        // Chaque appel déclenche l'envoi d'un e-mail (SMTP + file d'attente) : sans limite, un
        // compte non vérifié — ou un script détenant des identifiants — pourrait saturer la file
        // et l'IP d'envoi (bombing). 3 renvois/minute par compte ; le trait notifie le navigateur
        // (événement "throttled") qui décompte en direct et réactive le bouton à zéro.
        $throttleKey = 'email-verification:'.Auth::id();

        if ($this->isThrottled($throttleKey, 3)) {
            return;
        }

        RateLimiter::hit($throttleKey, 60);

        Auth::user()->sendEmailVerificationNotification();
        $this->sent = true;
    }
}

<?php

namespace App\Livewire\Auth;

use App\Actions\Fortify\PasswordValidationRules;
use App\Livewire\Concerns\ThrottlesWithCountdown;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.guest')]
class ResetPassword extends Component
{
    use PasswordValidationRules;
    use ThrottlesWithCountdown;

    public string $token = '';
    public string $email = '';
    public string $password = '';
    public string $password_confirmation = '';

    public function mount(string $token): void
    {
        $this->token = $token;
        $this->email = (string) request()->query('email', '');
    }

    public function resetPassword(ResetsUserPasswords $resetter): void
    {
        // La politique de mot de passe (12 caractères, majuscule, minuscule,
        // chiffre, caractère spécial) vient de Password::defaults(), définie
        // dans AppServiceProvider et appliquée via passwordRules() ci-dessous.
        $this->validate([
            'email' => ['required', 'string', 'email'],
            'password' => $this->passwordRules(),
        ]);

        // Le composant étant Livewire, le routeur n'applique aucun throttle sur cette action :
        // chaque soumission vérifie (et consomme) le jeton de réinitialisation. Le jeton est
        // aléatoire de 64 caractères — le risque de force brute est négligeable — mais on borne
        // quand même à 10 vérifications/minute par IP. Le quota n'est consommé qu'après une
        // validation réussie du formulaire : une faute de saisie ne bloque pas les autres
        // visiteurs situés derrière la même IP (NAT partagé).
        $throttleKey = 'password-reset:'.request()->ip();

        if ($this->isThrottled($throttleKey, 10)) {
            return;
        }

        RateLimiter::hit($throttleKey, 60);

        $status = Password::reset(
            [
                'email' => Str::lower(trim($this->email)),
                'password' => $this->password,
                'password_confirmation' => $this->password_confirmation,
                'token' => $this->token,
            ],
            fn ($user) => $resetter->reset($user, [
                'password' => $this->password,
                'password_confirmation' => $this->password_confirmation,
            ])
        );

        if ($status !== Password::PASSWORD_RESET) {
            $this->addError('email', 'Ce lien de réinitialisation est invalide ou a expiré.');

            return;
        }

        session()->flash('notice', 'Mot de passe mis à jour, vous pouvez vous connecter.');
        $this->redirectRoute('login', navigate: true);
    }
}

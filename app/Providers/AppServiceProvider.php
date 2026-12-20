<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Password reset emails link to the Next.js page (screen 13), in the user's language.
        ResetPassword::createUrlUsing(function (User $user, string $token) {
            $locale = in_array($user->locale, config('eventic.locales'), true) ? $user->locale : config('app.locale');

            return rtrim(config('eventic.frontend_url'), '/')."/{$locale}/auth/reset?".http_build_query([
                'token' => $token,
                'email' => $user->email,
            ]);
        });
    }
}

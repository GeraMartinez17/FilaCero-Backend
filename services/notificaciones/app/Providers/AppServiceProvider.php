<?php

namespace App\Providers;

use App\Mail\Transports\ResendTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Mail::extend('resend', function (array $config): ResendTransport {
            return new ResendTransport(
                (string) $config['api_key'],
                (string) $config['endpoint'],
                (int) ($config['timeout'] ?? 15),
            );
        });
    }
}

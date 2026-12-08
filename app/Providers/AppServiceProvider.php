<?php

namespace App\Providers;

use App\Mail\Transport\Smtp2GoTransport;
use Illuminate\Http\Client\Factory as HttpFactory;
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
        $this->registerSmtp2GoMailer();
    }

    /**
     * Register the "smtp2go" mail transport, which sends via the SMTP2GO HTTP API.
     */
    private function registerSmtp2GoMailer(): void
    {
        Mail::extend('smtp2go', function (array $config): Smtp2GoTransport {
            $key = $config['key'] ?? config('services.smtp2go.key');

            if (! is_string($key) || trim($key) === '') {
                throw new \RuntimeException(
                    'The SMTP2GO mailer requires an API key. Set SMTP2GO_API_KEY in your .env file.'
                );
            }

            return new Smtp2GoTransport(
                $this->app->make(HttpFactory::class),
                trim($key),
                $config['endpoint'] ?? config('services.smtp2go.endpoint'),
                (int) ($config['timeout'] ?? config('services.smtp2go.timeout', 30)),
            );
        });
    }
}

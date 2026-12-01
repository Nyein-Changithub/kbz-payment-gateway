<?php
namespace Nca\KbzPaymentGateway\Laravel;

use Illuminate\Support\ServiceProvider;
use GuzzleHttp\Client;
use Nca\KbzPaymentGateway\Configuration;
use Nca\KbzPaymentGateway\Gateway;
use Nca\KbzPaymentGateway\ResponseDecoder;
use Nca\KbzPaymentGateway\ResponseDecoderInterface;
use Nca\KbzPaymentGateway\WebhookVerifier;

final class KbzPaymentGatewayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/kbzpg.php', 'kbzpg_sdk');
        $this->app->singleton(Configuration::class, fn ($app) => new Configuration($app['config']->get('kbzpg_sdk', [])));
        if (!$this->app->bound('kbzpg.http_client')) {
            $this->app->singleton('kbzpg.http_client', fn () => new Client());
        }
        if (!$this->app->bound(ResponseDecoderInterface::class)) {
            $this->app->singleton(ResponseDecoderInterface::class, fn () => new ResponseDecoder());
        }
        $this->app->singleton(Gateway::class, fn ($app) => new Gateway($app->make(Configuration::class), $app->make('kbzpg.http_client'), $app->make(ResponseDecoderInterface::class)));
        $this->app->singleton(WebhookVerifier::class, fn ($app) => new WebhookVerifier($app->make(Configuration::class)));
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../../config/kbzpg.php'=>config_path('kbzpg_sdk.php')], 'kbzpg-config');
    }
}

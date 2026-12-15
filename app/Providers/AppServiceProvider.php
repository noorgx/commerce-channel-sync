<?php

namespace App\Providers;

use App\Domain\Channels\AmazonGateway;
use App\Domain\Channels\GatewayRegistry;
use App\Domain\Channels\ShopifyGateway;
use App\Domain\Channels\TiktokGateway;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(GatewayRegistry::class, fn ($app) => new GatewayRegistry([
            'shopify' => $app->make(ShopifyGateway::class),
            'tiktok' => $app->make(TiktokGateway::class),
            'amazon' => $app->make(AmazonGateway::class),
        ]));
    }

    public function boot(): void {}
}

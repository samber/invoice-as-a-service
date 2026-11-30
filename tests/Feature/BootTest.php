<?php

namespace Tests\Feature;

use Illuminate\Broadcasting\BroadcastServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Log\LogServiceProvider;
use Illuminate\Mail\MailServiceProvider;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationServiceProvider;
use Illuminate\View\ViewServiceProvider;
use App\Providers\AppServiceProvider;
use Tests\TestCase;

/**
 * The app boots through bootstrap/app.php and bootstrap/providers.php: config/app.php only
 * lists the framework providers the app relies on and the "Log" alias that source files import.
 */
class BootTest extends TestCase
{
    public function test_generate_route_is_registered(): void
    {
        $route = Route::getRoutes()->match(\Illuminate\Http\Request::create('/api/invoice/generate', 'POST'));

        $this->assertSame('api/invoice/generate', $route->uri());
    }

    public function test_framework_and_app_providers_are_loaded_once(): void
    {
        $loaded = $this->app->getLoadedProviders();

        foreach ([
            ViewServiceProvider::class,
            FilesystemServiceProvider::class,
            MailServiceProvider::class,
            ValidationServiceProvider::class,
            LogServiceProvider::class,
            AppServiceProvider::class,
        ] as $provider) {
            $this->assertArrayHasKey($provider, $loaded, $provider);
        }

        $this->assertCount(
            1,
            array_keys(array_filter(
                $this->app->make('config')->get('app.providers'),
                fn (string $provider) => $provider === AppServiceProvider::class,
            )),
            'AppServiceProvider is registered by bootstrap/providers.php only',
        );
    }

    public function test_broadcasting_is_not_loaded(): void
    {
        $this->assertArrayNotHasKey(BroadcastServiceProvider::class, $this->app->getLoadedProviders());
    }

    public function test_log_alias_resolves_to_the_facade(): void
    {
        $this->assertTrue(class_exists('Log'));
        $this->assertSame(\Illuminate\Support\Facades\Log::getFacadeRoot(), \Log::getFacadeRoot());
    }
}

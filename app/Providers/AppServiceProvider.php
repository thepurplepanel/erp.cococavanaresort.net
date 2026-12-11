<?php

namespace App\Providers;

use App\Http\Middleware\SetCurrentBranch;
use App\View\Composers\PanelHeaderComposer;
use App\View\Composers\PanelSidebarComposer;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Livewire;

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
        Livewire::addPersistentMiddleware([SetCurrentBranch::class]);
        Livewire::setUpdateRoute(fn ($handle, $path) => Route::post($path, $handle)
            ->middleware(['web', SetCurrentBranch::class]));
        View::composer('components.panel.header', PanelHeaderComposer::class);
        View::composer('components.panel.sidebar', PanelSidebarComposer::class);
    }
}

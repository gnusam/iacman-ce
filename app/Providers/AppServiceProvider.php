<?php

namespace App\Providers;

use Filament\Forms\Components\Select;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Every table of the kernel has a bigint key. Without this, a word that lands on a
        // {record} segment (/admin/resources/create, which has no create page) reaches
        // Postgres, which rejects it with a 500 instead of a 404. Set at register time so the
        // panel routes, added when the panel provider boots, all pick it up.
        Route::pattern('record', '[0-9]+');
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // A native select freezes some browsers on a long list; use Filament's own dropdown.
        Select::configureUsing(fn (Select $select) => $select->native(false));
        SelectFilter::configureUsing(fn (SelectFilter $filter) => $filter->native(false));
    }
}

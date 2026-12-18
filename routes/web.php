<?php

use App\Http\Controllers\LocaleController;
use App\Http\Controllers\ThemeController;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;

// The skeleton welcome page needs a Vite build the image does not ship: a visit to the
// root would answer 500. The application is the admin panel.
Route::redirect('/', '/admin');

Route::post('/locale/{locale}', LocaleController::class)
    ->whereIn('locale', SetLocale::SUPPORTED)
    ->middleware('auth')
    ->name('locale.update');

// The themes are read from the configuration by the controller, which answers 404 to an
// unknown one: a route constraint would be frozen with the route cache.
Route::post('/theme/{theme}', ThemeController::class)
    ->where('theme', '[A-Za-z0-9_-]+')
    ->middleware('auth')
    ->name('theme.update');

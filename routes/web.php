<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('/dashboard', 'pages::dashboard')
        ->name('dashboard');

    Route::middleware(['organization.access'])
        ->prefix('organizations/{organization}')
        ->name('organizations.')
        ->group(function () {
            Route::livewire('/dashboard', 'pages::organizations.dashboard')
                ->name('dashboard');

            Route::livewire('/workspace', 'pages::organizations.workspace')
                ->name('workspace');

            Route::livewire('/properties', 'pages::organizations.properties.index')
                ->name('properties.index');

            Route::livewire('/units', 'pages::organizations.units.index')
                ->name('units.index');

            Route::livewire('/tenants', 'pages::organizations.tenants.index')
                ->name('tenants.index');

            Route::livewire('/tenants/{tenant}', 'pages::organizations.tenants.show')
                ->name('tenants.show');

            Route::livewire('/leases', 'pages::organizations.leases.index')
                ->name('leases.index');

            Route::livewire('/leases/{lease}', 'pages::organizations.leases.show')
                ->name('leases.show');
        });
});

require __DIR__.'/settings.php';
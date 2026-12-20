<?php

use Illuminate\Support\Facades\Route;

// Fortify registers /register, /login, /logout, etc. (D-0015).
// Guests hitting "/" are sent to the registration page (bootstrap/app.php redirectGuestsTo).

Route::middleware('auth')->group(function () {
    Route::livewire('/', 'pages::home')->name('home');
    Route::livewire('/sources/{source}', 'pages::sources.show')->name('sources.show');
    Route::livewire('/knowhows', 'pages::knowhows.index')->name('knowhows.index');
    Route::livewire('/knowhows/{knowhow}', 'pages::knowhows.show')->name('knowhows.show');
    Route::livewire('/review', 'pages::review')->name('review');
    Route::livewire('/relations', 'pages::relations')->name('relations');
    Route::livewire('/ask', 'pages::ask')->name('ask');
});

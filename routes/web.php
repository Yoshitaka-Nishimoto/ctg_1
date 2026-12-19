<?php

use Illuminate\Support\Facades\Route;

// Guests are sent to the registration page; Fortify registers /register, /login, etc.
Route::get('/', function () {
    return auth()->check()
        ? view('home')
        : redirect()->route('register');
})->name('home');

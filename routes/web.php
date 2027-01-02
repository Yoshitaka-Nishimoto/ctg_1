<?php

use App\Http\Controllers\KnowhowVisualController;
use App\Http\Controllers\MindmapController;
use App\Http\Controllers\OkfExportController;
use Illuminate\Support\Facades\Route;

// Fortify registers /register, /login, /logout, etc. (D-0015).
// Guests are sent to the login page (bootstrap/app.php redirectGuestsTo, D-0025).

Route::middleware('auth')->group(function () {
    Route::livewire('/', 'pages::home')->name('home');
    Route::livewire('/sources/{source}', 'pages::sources.show')->name('sources.show');
    Route::get('/sources/{source}/okf', [OkfExportController::class, 'source'])->name('sources.okf');
    Route::livewire('/knowhows', 'pages::knowhows.index')->name('knowhows.index');
    Route::livewire('/knowhows/{knowhow}', 'pages::knowhows.show')->name('knowhows.show');
    Route::get('/knowhows/{knowhow}/okf', [OkfExportController::class, 'knowhow'])->name('knowhows.okf');
    Route::get('/knowhows/{knowhow}/visual', [KnowhowVisualController::class, 'show'])->name('knowhows.visual');
    Route::livewire('/review', 'pages::review')->name('review');
    Route::livewire('/relations', 'pages::relations')->name('relations');
    Route::livewire('/ask', 'pages::ask')->name('ask');
    Route::livewire('/research', 'pages::research')->name('research');
    Route::livewire('/quality', 'pages::quality')->name('quality');
    Route::livewire('/learning', 'pages::learning')->name('learning');
    Route::livewire('/ai-usage', 'pages::ai-usage.index')->name('ai-usage.index');
    Route::livewire('/okf/import', 'pages::okf.import')->name('okf.import');
    Route::livewire('/maintenance', 'pages::maintenance')->name('maintenance');
    Route::get('/maintenance/mindmap', [MindmapController::class, 'show'])->name('maintenance.mindmap');
});

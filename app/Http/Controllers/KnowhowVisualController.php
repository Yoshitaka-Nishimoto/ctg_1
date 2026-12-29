<?php

namespace App\Http\Controllers;

use App\Models\Knowhow;
use App\Services\Ai\KnowhowVisualService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves generated AI visual diagram images for know-how items behind auth (D-0045).
 */
class KnowhowVisualController extends Controller
{
    public function show(Knowhow $knowhow): StreamedResponse
    {
        $disk = Storage::disk(KnowhowVisualService::DISK);

        if (! $knowhow->hasVisual() || ! $disk->exists((string) $knowhow->visual_path)) {
            abort(404);
        }

        return $disk->response((string) $knowhow->visual_path, null, [
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}

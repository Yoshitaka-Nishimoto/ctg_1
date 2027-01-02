<?php

namespace App\Http\Controllers;

use App\Services\Docs\MindmapGenerator;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;

/**
 * Serves docs/ctg1_mindmap.html for the /maintenance architecture viewer.
 */
class MindmapController extends Controller
{
    public function show(MindmapGenerator $generator): Response
    {
        $path = base_path('docs/ctg1_mindmap.html');

        if (! File::isFile($path)) {
            $generator->generate();
        }

        abort_unless(File::isFile($path), 404);

        return response(File::get($path), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Knowhow;
use App\Models\Source;
use App\Services\Okf\OkfExporter;
use Illuminate\Http\Response;

/**
 * Download OKF v0.3 Markdown files directly from the browser (D-0038).
 */
class OkfExportController extends Controller
{
    public function source(Source $source, OkfExporter $exporter): Response
    {
        return response($exporter->formatSource($source), 200, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$exporter->filenameForSource($source).'"',
        ]);
    }

    public function knowhow(Knowhow $knowhow, OkfExporter $exporter): Response
    {
        return response($exporter->formatKnowhow($knowhow), 200, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$exporter->filenameForKnowhow($knowhow).'"',
        ]);
    }
}

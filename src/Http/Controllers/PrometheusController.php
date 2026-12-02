<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Routing\Controller as BaseController;
use Laravel\Horizon\Contracts\ExportsMeasurements;

class PrometheusController extends BaseController
{
    /**
     * Get the measurements of Horizon for Prometheus to scrape.
     *
     * This controller skips the dashboard authorization. The route is guarded by the IP allowlist.
     *
     * @param  \Laravel\Horizon\Contracts\ExportsMeasurements  $exporter
     * @return \Illuminate\Http\Response
     */
    public function index(ExportsMeasurements $exporter)
    {
        return response($exporter->export(), 200, [
            'Content-Type' => $exporter->contentType(),
            'Cache-Control' => 'no-store',
        ]);
    }
}

<?php

namespace Laravel\Horizon\Contracts;

interface ExportsMeasurements
{
    /**
     * Get the current measurements of Horizon in the exported format.
     *
     * @return string
     */
    public function export();

    /**
     * Get the content type of the exported format.
     *
     * @return string
     */
    public function contentType();
}

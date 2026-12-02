<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\EnsuresAdvancedDataImport;
use App\Http\Controllers\Concerns\QueuesImportBackgroundTask;
use App\Http\Controllers\Controller;
use App\Jobs\ImportSalesJob;
use Illuminate\Http\Request;

class SalesImportController extends Controller
{
    use EnsuresAdvancedDataImport;
    use QueuesImportBackgroundTask;

    /** POST /sales/import-batch */
    public function store(Request $request)
    {
        $this->ensureAdvancedDataImport($request, 'sales');

        return $this->queueImportBackgroundTask(
            $request,
            'sales_import',
            ImportSalesJob::class,
            'Historical sales import queued.',
        );
    }
}

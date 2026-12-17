<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Support\Reporting\PalletReportTemplates;
use Fleetbase\Support\Reporting\ReportSchemaRegistry;

/** The report templates, each with a query config the builder and the engine accept. */
class ReportTemplateController extends Controller
{
    public function index(ReportSchemaRegistry $registry)
    {
        return response()->json(['templates' => PalletReportTemplates::all($registry)]);
    }
}

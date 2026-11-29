<?php

namespace App\Enums;

/** report_exports.status (spec 20). FAILED is shown with its error and a Retry. */
enum ReportExportStatus: string
{
    case PENDING = 'PENDING';
    case PROCESSING = 'PROCESSING';
    case READY = 'READY';
    case FAILED = 'FAILED';
}

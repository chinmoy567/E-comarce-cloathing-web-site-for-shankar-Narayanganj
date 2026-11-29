<?php

namespace App\Services\LegacyImport;

use RuntimeException;

/** A problem with the export or the target database that stops the legacy import or check. */
class ImportException extends RuntimeException {}

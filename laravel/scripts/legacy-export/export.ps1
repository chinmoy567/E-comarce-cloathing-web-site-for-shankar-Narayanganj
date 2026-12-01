<#
.SYNOPSIS
  Exports the old Supabase (PostgreSQL) data into the folder `php artisan legacy:import` reads.
  Spec 23 section 5.2. Run it on the developer's machine, never on the shared host.

.DESCRIPTION
  READ ONLY. The database session is forced read-only, and the Storage calls are GET requests.
  Nothing in Supabase is changed or deleted.

  Writes, into -OutDir:
    manifest.json            row count per table + the money sums (orders, order_items, coupon_usages)
    <table>.csv              one per table, UTF-8, header row, NULL written as \N,
                             booleans 1/0, jsonb as text, timestamps as UTC 'YYYY-MM-DD HH24:MI:SS.US'
    files/<bucket>/<path>    every stored file that storage_objects lists (same object paths)

  Needs psql (PostgreSQL client) on PATH, and these environment variables, set in your own
  shell for this run (never in a file that is committed):
    SUPABASE_DB_URL            postgresql://... connection string (use the read-only / pooler user if you have one)
    SUPABASE_URL               https://<project>.supabase.co          (only for the file download)
    SUPABASE_SERVICE_ROLE_KEY  service-role key                        (only for the file download)

  Rehearsal: run while the old site is live. Cut-over: put the old site in maintenance mode first,
  so no order is placed during the export.

.EXAMPLE
  $env:SUPABASE_DB_URL = 'postgresql://...'
  .\export.ps1 -OutDir C:\exports\rehearsal-1
  cd laravel; php artisan migrate:fresh --seed; php artisan legacy:import C:\exports\rehearsal-1
#>
param(
    [Parameter(Mandatory = $true)][string]$OutDir,
    [switch]$SkipFiles
)

$ErrorActionPreference = 'Stop'

if (-not $env:SUPABASE_DB_URL) { throw 'Set SUPABASE_DB_URL in this shell first.' }
if (-not (Get-Command psql -ErrorAction SilentlyContinue)) { throw 'psql is not on PATH. Install the PostgreSQL client tools.' }
if ((Test-Path $OutDir) -and (Get-ChildItem $OutDir -Force | Select-Object -First 1)) {
    throw "$OutDir is not empty. Use a new folder for every export."
}
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null
$OutDir = (Resolve-Path $OutDir).Path

# Belt and braces: this session can not write.
$env:PGOPTIONS = '-c default_transaction_read_only=on'
$env:PGCLIENTENCODING = 'UTF8'

# Export order (spec 23 5.2 step 3). refresh_tokens and schema_migrations are NOT exported (step 4).
$tables = @(
    'geo_divisions', 'geo_districts', 'geo_upazilas', 'customers', 'users', 'permissions',
    'user_permissions', 'categories', 'products', 'product_attributes', 'product_attribute_values',
    'product_variants', 'product_variant_values', 'storage_objects', 'product_images', 'couriers',
    'courier_location_mappings', 'shipping_zones', 'shipping_zone_districts', 'shipping_rates',
    'shipping_unmatched_districts', 'coupons', 'coupon_products', 'coupon_categories', 'campaigns',
    'homepage_sections', 'homepage_section_products', 'homepage_section_categories',
    'campaign_products', 'campaign_categories', 'orders', 'order_items', 'coupon_usages',
    'order_status_history', 'shipments', 'courier_requests', 'shipment_sync_events',
    'courier_webhook_deliveries', 'customer_risk_checks', 'meta_pixels', 'meta_event_log', 'carts',
    'cart_items', 'wishlist_items', 'email_verification_tokens', 'one_time_codes', 'audit_logs',
    'report_daily_sales', 'report_exports'
)
# Expired rows are not worth moving (open decision O-6): only live ones are exported.
$liveOnly = @{
    'one_time_codes'            = 'expires_at > now() AND consumed_at IS NULL AND invalidated_at IS NULL'
    'email_verification_tokens' = 'expires_at > now() AND consumed_at IS NULL'
}

function Invoke-Psql([string]$Sql) {
    $out = & psql --no-psqlrc -X -q -v ON_ERROR_STOP=1 -At $env:SUPABASE_DB_URL -c $Sql
    if ($LASTEXITCODE -ne 0) { throw "psql failed. Nothing was changed in Supabase." }
    return $out
}

$manifest = [ordered]@{ exported_at = (Get-Date).ToUniversalTime().ToString('o'); tables = [ordered]@{}; money = [ordered]@{} }

foreach ($table in $tables) {
    # Column list read from the live schema, so the export always matches the real columns.
    $columns = Invoke-Psql "SELECT column_name || '|' || data_type FROM information_schema.columns WHERE table_schema = 'public' AND table_name = '$table' ORDER BY ordinal_position"
    if (-not $columns) { throw "Table $table was not found in the public schema." }

    $select = foreach ($line in $columns) {
        $name, $type = $line -split '\|', 2
        switch -Regex ($type) {
            '^timestamp with time zone$'    { "to_char(`"$name`" AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') AS `"$name`"" }
            '^timestamp without time zone$' { "to_char(`"$name`", 'YYYY-MM-DD HH24:MI:SS.US') AS `"$name`"" }
            '^boolean$'                     { "(`"$name`")::int AS `"$name`"" }
            '^jsonb?$'                      { "`"$name`"::text AS `"$name`"" }
            default                         { "`"$name`"" }
        }
    }

    $where = if ($liveOnly.ContainsKey($table)) { "WHERE $($liveOnly[$table])" } else { '' }
    $file = Join-Path $OutDir "$table.csv"
    $copy = "\copy (SELECT $($select -join ', ') FROM public.$table $where ORDER BY 1) TO '$($file -replace '\\', '/')' WITH (FORMAT csv, HEADER, NULL '\N')"
    & psql --no-psqlrc -X -q -v ON_ERROR_STOP=1 $env:SUPABASE_DB_URL -c $copy
    if ($LASTEXITCODE -ne 0) { throw "Export of $table failed." }

    $count = [int](Invoke-Psql "SELECT count(*) FROM public.$table $where")
    $manifest.tables[$table] = [ordered]@{ rows = $count }
    Write-Host ('{0,-32} {1} rows' -f $table, $count)
}

# Money sums, to the paisa (spec 23 5.2 step 6).
$money = @{
    'orders.subtotal' = 'orders'; 'orders.discount_amount' = 'orders'; 'orders.shipping_amount' = 'orders'
    'orders.total_amount' = 'orders'; 'order_items.line_total' = 'order_items'; 'coupon_usages.discount_amount' = 'coupon_usages'
}
foreach ($key in ($money.Keys | Sort-Object)) {
    $t, $c = $key -split '\.'
    $manifest.money[$key] = (Invoke-Psql "SELECT COALESCE(SUM($c), 0)::numeric(18,2) FROM public.$t").Trim()
}

[System.IO.File]::WriteAllText((Join-Path $OutDir 'manifest.json'), ($manifest | ConvertTo-Json -Depth 5), (New-Object System.Text.UTF8Encoding($false)))

# Stored files: same object paths, under files/<bucket>/ (spec 23 5.2 step 5).
if (-not $SkipFiles) {
    if (-not $env:SUPABASE_URL -or -not $env:SUPABASE_SERVICE_ROLE_KEY) { throw 'Set SUPABASE_URL and SUPABASE_SERVICE_ROLE_KEY, or pass -SkipFiles.' }
    $headers = @{ Authorization = "Bearer $($env:SUPABASE_SERVICE_ROLE_KEY)"; apikey = $env:SUPABASE_SERVICE_ROLE_KEY }
    $objects = Import-Csv (Join-Path $OutDir 'storage_objects.csv') | Where-Object { $_.deleted_at -eq '\N' }
    $n = 0
    foreach ($o in $objects) {
        $target = Join-Path $OutDir (Join-Path 'files' (Join-Path $o.bucket ($o.object_path -replace '/', '\')))
        New-Item -ItemType Directory -Force -Path (Split-Path $target) | Out-Null
        $encoded = ($o.object_path -split '/' | ForEach-Object { [uri]::EscapeDataString($_) }) -join '/'
        $url = "$($env:SUPABASE_URL.TrimEnd('/'))/storage/v1/object/authenticated/$($o.bucket)/$encoded"
        Invoke-WebRequest -Uri $url -Headers $headers -OutFile $target -UseBasicParsing | Out-Null
        $actual = (Get-FileHash -Algorithm SHA256 $target).Hash.ToLower()
        if ($actual -ne $o.checksum_sha256.ToLower()) { throw "Checksum mismatch for $($o.bucket)/$($o.object_path)" }
        $n++
    }
    Write-Host "$n stored files downloaded and checked against storage_objects.checksum_sha256"
}

Write-Host "`nExport written to $OutDir"
Write-Host 'Next, on the target machine:  php artisan migrate:fresh --seed ; php artisan legacy:import <folder> ; php artisan legacy:verify <folder>'

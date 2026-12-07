<?php
declare(strict_types=1);
require __DIR__ . '/../../lib/bootstrap.php';

// Pro-tier feature: IOC feed export (CSV) for ingestion into a SIEM.
$rows = Db::pdo()->query(
    "SELECT i->>'type' AS type, i->>'value' AS value, a.id AS asset_id, a.original_name, a.sha256, a.processed_at
       FROM assets a, jsonb_array_elements(coalesce(a.metadata->'security'->'iocs', '[]'::jsonb)) AS i
      WHERE a.status = 'ready'
      ORDER BY a.processed_at DESC"
)->fetchAll();

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="iocs-' . gmdate('Ymd-His') . '.csv"');

$out = fopen('php://output', 'w');
fputcsv($out, ['ioc_type', 'ioc_value', 'asset_id', 'source_file', 'source_sha256', 'processed_at'], ',', '"', '\\');
foreach ($rows as $r) {
    // Neutralise spreadsheet formula injection in exported values
    $r = array_map(fn($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, $r);
    fputcsv($out, array_values($r), ',', '"', '\\');
}
fclose($out);

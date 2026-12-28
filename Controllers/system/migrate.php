<?php
header("Content-Type: application/json");

require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/schema_helper.php";

$suvicharResult = ensureDailySuvicharSchema($pdo, true);
$smartDocResult = ensureSmartDocumentsSchema($pdo, true);
$rasoiResult = ensureRasoiSchema($pdo, true);
$celebrationsResult = ensureCelebrationsSchema($pdo, true);
$securityPerfResult = ensureSecurityAndPerformanceSchema($pdo, true);

$suvicharCols = $pdo->query("SHOW COLUMNS FROM daily_suvichars")->fetchAll(PDO::FETCH_ASSOC);
$smartDocTables = $pdo->query("SHOW TABLES LIKE '%document%'")->fetchAll(PDO::FETCH_COLUMN);
$rasoiCount = (int)$pdo->query("SELECT COUNT(*) FROM rasoi_recipes WHERE is_delete = 0")->fetchColumn();
$eventCols = $pdo->query("SHOW COLUMNS FROM life_events")->fetchAll(PDO::FETCH_COLUMN);

echo json_encode([
    'status' => true,
    'message' => 'Schema migrations executed successfully',
    'suvichar' => [
        'result' => $suvicharResult,
        'columns' => array_column($suvicharCols, 'Field')
    ],
    'smart_documents' => [
        'result' => $smartDocResult,
        'tables' => $smartDocTables
    ],
    'rasoi' => [
        'result' => $rasoiResult,
        'recipe_count' => $rasoiCount
    ],
    'celebrations' => [
        'result' => $celebrationsResult,
        'life_events_columns' => $eventCols
    ],
    'security_performance' => $securityPerfResult
], JSON_PRETTY_PRINT);
exit;

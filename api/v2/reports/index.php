<?php

require_once __DIR__ . '/ReportRequest.php';
require_once __DIR__ . '/ReportConfig.php';
require_once __DIR__ . '/ReportDatabase.php';
require_once __DIR__ . '/DailyCollection.php';
require_once __DIR__ . '/DueList.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    $config = new ReportConfig();
    ReportRequest::authorize($config);
    $report = basename(rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'));
    $request = new ReportRequest($_GET);

    switch ($report) {
        case 'daily-collection':
            list($from, $to) = $request->dateRange(true);
            $db = new ReportDatabase($request->positiveInteger('session_year_id'), $config);
            $data = (new DailyCollection($db))->read($from, $to);
            break;
        case 'due-list':
            list($from, $to) = $request->dateRange(false);
            $filters = $request->dueFilters();
            $db = new ReportDatabase($request->positiveInteger('session_year_id'), $config);
            $data = (new DueList($db))->read($filters, $from, $to);
            break;
        case 'filter-options':
            $data = (new ReportDatabase(null, $config))->filterOptions();
            break;
        default:
            throw new ReportError('Report not found.', 404);
    }

    $body = json_encode(['data' => $data], JSON_UNESCAPED_UNICODE);
    if ($body === false) {
        throw new RuntimeException('Could not encode report JSON.');
    }
    echo $body;
} catch (ReportError $error) {
    http_response_code($error->getCode());
    echo json_encode(['error' => $error->getMessage()]);
} catch (Exception $error) {
    error_log('School reports API failed: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'The report could not be generated.']);
}

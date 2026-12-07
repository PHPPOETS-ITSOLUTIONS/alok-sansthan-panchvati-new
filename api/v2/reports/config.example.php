<?php

if (!class_exists('ReportRequest', false)) {
    http_response_code(404);
    exit;
}

return [
    'ALOK_REPORTS_API_TOKEN' => '',
    // Set these if PHP-FPM does not already supply the database connection settings.
    // 'DB_HOST' => '127.0.0.1',
    // 'DB_PORT' => '3306',
    // 'DB_USER' => 'your-database-user',
    // 'DB_PASS' => 'your-database-password',
];

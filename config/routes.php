<?php
declare(strict_types=1);

// Only fixed, reviewed method/path pairs belong here. The same list drives
// discovery, OAuth grants and forwarding. A host alone grants no access.
return [
    'GET /v1/metrics/catalog' => [
        'audience' => 'bias', 'access' => 'public', 'scope' => null,
        'upstream' => '/api/v1/public/metrics', 'query' => ['domain'],
    ],
    'GET /v1/core2/integrations/bi/workforce-summary' => [
        'audience' => 'core2', 'scope' => 'core2:workforce-summary:read',
        'upstream' => '/api/v1/integration/bi/workforce-summary', 'query' => ['cursor', 'limit'],
    ],
    'GET /v1/core2/integrations/bi/attendance-summary' => [
        'audience' => 'core2', 'scope' => 'core2:attendance-summary:read',
        'upstream' => '/api/v1/integration/bi/attendance-summary', 'query' => ['cursor', 'limit', 'start_date', 'end_date'],
    ],
    'GET /v1/bias/summary' => [
        'audience' => 'bias', 'scope' => 'bias:analytics:read',
        'upstream' => '/api/v1/public/summary', 'query' => [],
    ],
    'GET /v1/bias/kpis' => [
        'audience' => 'bias', 'scope' => 'bias:analytics:read',
        'upstream' => '/api/v1/public/kpis', 'query' => ['department_id', 'category', 'status'],
    ],
    'GET /v1/bias/kpis/history' => [
        'audience' => 'bias', 'scope' => 'bias:analytics:read',
        'upstream' => '/api/v1/public/kpis/history', 'query' => ['kpi_id', 'code', 'kpi_code', 'limit'],
    ],
    'GET /v1/bias/forecasts' => [
        'audience' => 'bias', 'scope' => 'bias:analytics:read',
        'upstream' => '/api/v1/public/forecasts', 'query' => ['metric_code', 'limit'],
    ],
    'GET /v1/bias/alerts' => [
        'audience' => 'bias', 'scope' => 'bias:analytics:read',
        'upstream' => '/api/v1/public/alerts', 'query' => ['severity', 'limit'],
    ],
    'GET /v1/bias/reports/statutory' => [
        'audience' => 'bias', 'scope' => 'bias:analytics:read',
        'upstream' => '/api/v1/public/reports/statutory', 'query' => ['limit'],
    ],
    'POST /v1/bias/ingest' => [
        'audience' => 'bias', 'scope' => 'bias:ingest:write',
        'upstream' => '/api/v1/public/ingest', 'query' => [], 'source_module_header' => true,
    ],
    'POST /v1/bias/ingest/batch' => [
        'audience' => 'bias', 'scope' => 'bias:ingest:write',
        'upstream' => '/api/v1/public/ingest/batch', 'query' => [], 'source_module_header' => true,
    ],
];

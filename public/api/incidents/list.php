
<?php
/**
 * MDRRMO Response Emergency System
 * Command Center - Incident List API
 *
 * Endpoint:
 * GET /api/incidents/list.php
 *
 * Optional query parameters:
 * ?status=reported
 * ?type=Flood
 * ?limit=100
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

/**
 * JSON response helper.
 */
function mdrrmoIncidentListResponse(
    int $statusCode,
    array $payload
): void {
    http_response_code($statusCode);

    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

// Handle preflight requests.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Only GET requests are allowed.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');

    mdrrmoIncidentListResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET to retrieve incidents.'
    ]);
}

// Get API key from Render environment variables.
$expectedApiKey = trim((string) getenv('MDRRMO_API_KEY'));

if ($expectedApiKey === '') {
    error_log('MDRRMO_API_KEY environment variable is not configured.');

    mdrrmoIncidentListResponse(503, [
        'success' => false,
        'message' => 'Incident service is not configured.'
    ]);
}

// Retrieve Authorization header.
$providedApiKey = $_SERVER['HTTP_AUTHORIZATION']
    ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
    ?? '';

if ($providedApiKey === '' && function_exists('getallheaders')) {
    $headers = getallheaders();

    foreach ($headers as $name => $value) {
        if (strtolower($name) === 'authorization') {
            $providedApiKey = $value;
            break;
        }
    }
}

// Extract Bearer token.
if (stripos($providedApiKey, 'Bearer ') === 0) {
    $providedApiKey = trim(substr($providedApiKey, 7));
}

// Safe diagnostic logging.
error_log('MDRRMO API key diagnostic: ' . json_encode([
    'render_key_exists' => $expectedApiKey !== '',
    'render_key_length' => strlen($expectedApiKey),
    'authorization_header_received' => $providedApiKey !== '',
    'received_key_length' => strlen($providedApiKey),
    'keys_match' => (
        $providedApiKey !== '' &&
        hash_equals($expectedApiKey, $providedApiKey)
    )
]));

// Verify API key.
if (
    $providedApiKey === '' ||
    !hash_equals($expectedApiKey, $providedApiKey)
) {
    mdrrmoIncidentListResponse(401, [
        'success' => false,
        'message' => 'Unauthorized. Valid API credentials are required.'
    ]);
}

try {
    // Load PostgreSQL connection helper.
    $databaseFile = dirname(__DIR__, 3)
        . '/src/db_connection.php';

    if (
        !is_file($databaseFile) ||
        !is_readable($databaseFile)
    ) {
        throw new RuntimeException(
            'Database connection helper not found or unreadable.'
        );
    }

    require_once $databaseFile;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() is not defined.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database helper did not return a valid PDO connection.'
        );
    }

    // Build incident query.
    // Only photo availability is returned, never photo binary data.
    $sql = '
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            status,
            reported_at,
            (photo_data IS NOT NULL) AS photo_available
        FROM public.emergency_incidents
        WHERE 1 = 1
    ';

    $params = [];

    // Optional status filter.
    if (
        isset($_GET['status']) &&
        trim((string) $_GET['status']) !== ''
    ) {
        $sql .= ' AND LOWER(status) = LOWER(:status)';
        $params['status'] = trim((string) $_GET['status']);
    }

    // Optional emergency type filter.
    if (
        isset($_GET['type']) &&
        trim((string) $_GET['type']) !== ''
    ) {
        $sql .= ' AND LOWER(emergency_type) = LOWER(:type)';
        $params['type'] = trim((string) $_GET['type']);
    }

    // Validate requested limit.
    $requestedLimit = filter_input(
        INPUT_GET,
        'limit',
        FILTER_VALIDATE_INT
    );

    if ($requestedLimit === false || $requestedLimit === null) {
        $requestedLimit = 100;
    }

    $limit = max(1, min(500, $requestedLimit));

    $sql .= '
        ORDER BY reported_at DESC NULLS LAST, incident_id DESC
        LIMIT ' . $limit;

    // Execute query.
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Convert database values.
    foreach ($incidents as &$incident) {

        if (isset($incident['incident_id'])) {
            $incident['incident_id'] =
                (int) $incident['incident_id'];
        }

        if (
            isset($incident['persons_affected']) &&
            is_numeric($incident['persons_affected'])
        ) {
            $incident['persons_affected'] =
                (int) $incident['persons_affected'];
        }

        foreach (
            ['latitude', 'longitude', 'gps_accuracy'] as $field
        ) {
            if (
                isset($incident[$field]) &&
                is_numeric($incident[$field])
            ) {
                $incident[$field] =
                    (float) $incident[$field];
            }
        }

        // Convert PostgreSQL boolean to PHP boolean.
        $incident['photo_available'] =
            filter_var(
                $incident['photo_available'] ?? false,
                FILTER_VALIDATE_BOOLEAN
            );
    }

    unset($incident);

    // Return incident data.
    mdrrmoIncidentListResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'data' => $incidents
    ]);

} catch (Throwable $e) {

    error_log(
        'MDRRMO incident list API error: ' .
        $e->getMessage()
    );

    mdrrmoIncidentListResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check the Render server logs.'
    ]);
}

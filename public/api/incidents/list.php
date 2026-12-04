<?php
declare(strict_types=1);

/**
 * MDRRMO Response Emergency System
 * Command Center - Incident List API
 *
 * GET /api/incidents/list.php
 */

ob_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

function mdrrmoIncidentListResponse(int $statusCode, array $payload): void
{
    if (ob_get_level() > 0) {
        ob_clean();
    }

    http_response_code($statusCode);

    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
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
        'message' => 'Method not allowed. Use GET.'
    ]);
}

// Verify API key.
$expectedApiKey = trim((string) getenv('MDRRMO_API_KEY'));

$providedApiKey = $_SERVER['HTTP_AUTHORIZATION']
    ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
    ?? '';

if ($providedApiKey === '' && function_exists('getallheaders')) {
    foreach (getallheaders() as $name => $value) {
        if (strtolower($name) === 'authorization') {
            $providedApiKey = $value;
            break;
        }
    }
}

if (preg_match('/^Bearer\s+(.+)$/i', trim($providedApiKey), $matches)) {
    $providedApiKey = trim($matches[1]);
}

if ($expectedApiKey === '') {
    mdrrmoIncidentListResponse(503, [
        'success' => false,
        'message' => 'Incident service is not configured.'
    ]);
}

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
    $databaseFile = dirname(__DIR__, 3)
        . '/src/db_connection.php';

    if (!is_file($databaseFile) || !is_readable($databaseFile)) {
        throw new RuntimeException('Database connection helper unavailable.');
    }

    require_once $databaseFile;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException('Database connection function unavailable.');
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Invalid database connection.');
    }

    $sql = '
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            barangay,
            status,
            reported_at,
            (photo_data IS NOT NULL) AS photo_available
        FROM public.emergency_incidents
        WHERE 1 = 1
    ';

    $params = [];

    if (isset($_GET['status']) && trim((string) $_GET['status']) !== '') {
        $sql .= ' AND LOWER(status) = LOWER(:status)';
        $params['status'] = trim((string) $_GET['status']);
    }

    if (isset($_GET['type']) && trim((string) $_GET['type']) !== '') {
        $sql .= ' AND LOWER(emergency_type) = LOWER(:type)';
        $params['type'] = trim((string) $_GET['type']);
    }

    $requestedLimit = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT);

    if ($requestedLimit === false || $requestedLimit === null) {
        $requestedLimit = 100;
    }

    $limit = max(1, min(500, $requestedLimit));

    $sql .= '
        ORDER BY reported_at DESC NULLS LAST, incident_id DESC
        LIMIT ' . $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($incidents as &$incident) {
        $incident['incident_id'] = (int) $incident['incident_id'];

        if (isset($incident['persons_affected']) &&
            is_numeric($incident['persons_affected'])) {
            $incident['persons_affected'] =
                (int) $incident['persons_affected'];
        }

        foreach (['latitude', 'longitude', 'gps_accuracy'] as $field) {
            if (isset($incident[$field]) && is_numeric($incident[$field])) {
                $incident[$field] = (float) $incident[$field];
            }
        }

        $incident['photo_available'] = filter_var(
            $incident['photo_available'] ?? false,
            FILTER_VALIDATE_BOOLEAN
        );
    }

    unset($incident);

    mdrrmoIncidentListResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'data' => $incidents
    ]);

} catch (Throwable $e) {
    error_log('MDRRMO incident list API error: ' . $e->getMessage());

    mdrrmoIncidentListResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports.'
    ]);
}

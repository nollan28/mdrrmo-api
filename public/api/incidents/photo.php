<?php
declare(strict_types=1);

/**
 * MDRRMO Response Emergency System
 * Retrieve an incident photo from PostgreSQL.
 *
 * Endpoint:
 * GET /api/incidents/photo.php?id=123
 */

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

function sendError(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');

    echo json_encode([
        'success' => false,
        'message' => $message
    ]);
    exit;
}

// Allow GET only.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    sendError(405, 'Method not allowed.');
}

// Verify API key.
$apiKey = getenv('MDRRMO_API_KEY');

$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

if ($apiKey === false || $apiKey === '') {
    sendError(500, 'API authentication is not configured.');
}

if (
    !preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches) ||
    !hash_equals($apiKey, trim($matches[1]))
) {
    sendError(401, 'Unauthorized.');
}

// Validate incident ID.
$incidentId = filter_input(
    INPUT_GET,
    'id',
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($incidentId === false || $incidentId === null) {
    sendError(400, 'A valid incident ID is required.');
}

try {
    require_once dirname(__DIR__, 3) . '/src/db_connection.php';

    $pdo = getDatabaseConnection();

    $stmt = $pdo->prepare("
        SELECT
            photo_data,
            photo_mime_type,
            photo_size
        FROM public.emergency_incidents
        WHERE incident_id = :incident_id
        LIMIT 1
    ");

    $stmt->execute([
        ':incident_id' => $incidentId
    ]);

    $photo = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$photo || $photo['photo_data'] === null) {
        sendError(404, 'No photo is available for this incident.');
    }

    $mimeType = strtolower(trim((string) $photo['photo_mime_type']));

    $allowedTypes = [
        'image/jpeg',
        'image/png',
        'image/webp'
    ];

    if (!in_array($mimeType, $allowedTypes, true)) {
        sendError(415, 'Unsupported photo format.');
    }

    $imageData = $photo['photo_data'];

    if (is_resource($imageData)) {
        $imageData = stream_get_contents($imageData);
    }

    if (!is_string($imageData) || $imageData === '') {
        sendError(500, 'Unable to read the stored photo.');
    }

    // Handle PostgreSQL hexadecimal BYTEA representation.
    if (str_starts_with($imageData, '\x')) {
        $decoded = hex2bin(substr($imageData, 2));

        if ($decoded === false) {
            sendError(500, 'Unable to decode the stored photo.');
        }

        $imageData = $decoded;
    }

    header('Content-Type: ' . $mimeType);
    header('Content-Disposition: inline');
    header('Content-Length: ' . strlen($imageData));

    http_response_code(200);
    echo $imageData;
    exit;

} catch (Throwable $e) {
    error_log('MDRRMO photo retrieval error: ' . $e->getMessage());

    sendError(500, 'Unable to retrieve the incident photo.');
}


<?php
declare(strict_types=1);

ob_start();

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

function mdrrmoPhotoError(int $status, string $message): void
{
    if (ob_get_level() > 0) {
        ob_clean();
    }

    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');

    echo json_encode([
        'success' => false,
        'message' => $message
    ]);

    exit;
}

// Only GET requests are allowed.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    mdrrmoPhotoError(405, 'Method not allowed.');
}

// Read API key from Render.
$expectedApiKey = trim((string) getenv('MDRRMO_API_KEY'));

// Read Authorization header using multiple methods.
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

// Extract Bearer token.
if (preg_match('/^Bearer\s+(.+)$/i', trim($providedApiKey), $matches)) {
    $providedApiKey = trim($matches[1]);
}

if ($expectedApiKey === '') {
    mdrrmoPhotoError(503, 'API authentication is not configured.');
}

// Verify API key.
if (
    $providedApiKey === '' ||
    !hash_equals($expectedApiKey, $providedApiKey)
) {
    error_log('MDRRMO photo authentication failed: ' . json_encode([
        'render_key_exists' => $expectedApiKey !== '',
        'authorization_header_received' => $providedApiKey !== '',
        'received_key_length' => strlen($providedApiKey),
        'keys_match' => $providedApiKey !== ''
            && hash_equals($expectedApiKey, $providedApiKey)
    ]));

    mdrrmoPhotoError(401, 'Unauthorized. Valid API credentials are required.');
}

// Validate incident ID.
$incidentId = filter_input(
    INPUT_GET,
    'id',
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($incidentId === false || $incidentId === null) {
    mdrrmoPhotoError(400, 'A valid incident ID is required.');
}

try {
    require_once dirname(__DIR__, 3) . '/src/db_connection.php';

    $pdo = getDatabaseConnection();

    $stmt = $pdo->prepare("
        SELECT photo_data, photo_mime_type, photo_size
        FROM public.emergency_incidents
        WHERE incident_id = :incident_id
        LIMIT 1
    ");

    $stmt->execute([
        ':incident_id' => $incidentId
    ]);

    $photo = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$photo || $photo['photo_data'] === null) {
        mdrrmoPhotoError(404, 'No photo is available for this incident.');
    }

    $mimeType = strtolower(trim((string) $photo['photo_mime_type']));

    $allowedTypes = [
        'image/jpeg',
        'image/png',
        'image/webp'
    ];

    if (!in_array($mimeType, $allowedTypes, true)) {
        mdrrmoPhotoError(415, 'Unsupported photo format.');
    }

    $imageData = $photo['photo_data'];

    if (is_resource($imageData)) {
        $imageData = stream_get_contents($imageData);
    }

    if (!is_string($imageData) || $imageData === '') {
        mdrrmoPhotoError(500, 'Unable to read the stored photo.');
    }

    // Decode PostgreSQL BYTEA hexadecimal representation if necessary.
    if (str_starts_with($imageData, '\\x')) {
        $decoded = hex2bin(substr($imageData, 2));

        if ($decoded === false) {
            mdrrmoPhotoError(500, 'Unable to decode the stored photo.');
        }

        $imageData = $decoded;
    }

    // Remove buffered output before sending image bytes.
    if (ob_get_level() > 0) {
        ob_clean();
    }

    header('Content-Type: ' . $mimeType);
    header('Content-Disposition: inline');
    header('Content-Length: ' . strlen($imageData));

    http_response_code(200);

    echo $imageData;
    exit;

} catch (Throwable $e) {
    error_log('MDRRMO photo retrieval error: ' . $e->getMessage());

    mdrrmoPhotoError(500, 'Unable to retrieve the incident photo.');
}

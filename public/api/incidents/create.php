<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Saves incident details, barangay, and uploaded photos in PostgreSQL.
 */

// =====================================================
// 1. CORS CONFIGURATION
// =====================================================

$allowedOrigins = [
    'https://mdrrmo-emergency-uyf0.hatchable.site',
    'https://mdrrmo-constituents-9za6.hatchable.site',
    'https://mdrrmo-constituents-u4ln.hatchable.site'
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}

header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

// =====================================================
// 2. JSON RESPONSE FUNCTION
// =====================================================

function respond(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES |
        JSON_UNESCAPED_UNICODE |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

// =====================================================
// 3. VALIDATE ORIGIN
// =====================================================

if ($origin !== '' && !in_array($origin, $allowedOrigins, true)) {
    respond(403, [
        'success' => false,
        'message' => 'This website is not authorized to access the API.'
    ]);
}

// =====================================================
// 4. HANDLE OPTIONS REQUEST
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// =====================================================
// 5. ALLOW POST ONLY
// =====================================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');

    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

// =====================================================
// 6. PROCESS EMERGENCY REPORT
// =====================================================

$pdo = null;

try {

    require_once __DIR__ . '/../../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    // -------------------------------------------------
    // Read submitted form data
    // -------------------------------------------------

    $emergencyType = trim((string)($_POST['emergency_type'] ?? ''));
    $description = trim((string)($_POST['description'] ?? ''));
    $barangay = trim((string)($_POST['barangay'] ?? ''));

    $personsRaw = $_POST['persons_affected'] ?? null;
    $latitudeRaw = $_POST['latitude'] ?? null;
    $longitudeRaw = $_POST['longitude'] ?? null;
    $accuracyRaw = $_POST['gps_accuracy'] ?? null;

    // =================================================
    // 7. VALIDATE EMERGENCY TYPE
    // =================================================

    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Earthquake',
        'Other'
    ];

    if (!in_array($emergencyType, $allowedTypes, true)) {
        respond(422, [
            'success' => false,
            'message' => 'Please select a valid emergency type.'
        ]);
    }

    // =================================================
    // 8. VALIDATE DESCRIPTION
    // =================================================

    if ($description === '') {
        respond(422, [
            'success' => false,
            'message' => 'Please describe the emergency.'
        ]);
    }

    if (strlen($description) > 5000) {
        respond(422, [
            'success' => false,
            'message' => 'The description must not exceed 5000 characters.'
        ]);
    }

    // =================================================
    // 9. VALIDATE PERSONS AFFECTED
    // =================================================

    if (
        $personsRaw === null ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int)$personsRaw < 0
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Enter a valid number of persons affected.'
        ]);
    }

    $personsAffected = (int)$personsRaw;

    // =================================================
    // 10. VALIDATE GPS COORDINATES
    // =================================================

    if (
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Valid GPS latitude and longitude are required.'
        ]);
    }

    $latitude = (float)$latitudeRaw;
    $longitude = (float)$longitudeRaw;

    if (
        $latitude < -90 || $latitude > 90 ||
        $longitude < -180 || $longitude > 180
    ) {
        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are outside the valid range.'
        ]);
    }

    // =================================================
    // 11. VALIDATE GPS ACCURACY
    // =================================================

    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {

        if (!is_numeric($accuracyRaw) || (float)$accuracyRaw < 0) {
            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    // =================================================
    // 12. VALIDATE AND READ OPTIONAL PHOTO
    // =================================================

    $photoData = null;
    $photoMimeType = null;
    $photoSize = null;

    if (isset($_FILES['photo'])) {

        $photo = $_FILES['photo'];

        if (!isset($photo['error'])) {
            respond(422, [
                'success' => false,
                'message' => 'Invalid photo upload.'
            ]);
        }

        if ($photo['error'] !== UPLOAD_ERR_NO_FILE) {

            if ($photo['error'] !== UPLOAD_ERR_OK) {
                respond(422, [
                    'success' => false,
                    'message' => 'The photo upload failed. Please try again.'
                ]);
            }

            $photoSize = (int)$photo['size'];

            if ($photoSize <= 0 || $photoSize > 5 * 1024 * 1024) {
                respond(422, [
                    'success' => false,
                    'message' => 'The photo must be greater than 0 bytes and must not exceed 5 MB.'
                ]);
            }

            if (
                !is_uploaded_file($photo['tmp_name']) ||
                !is_readable($photo['tmp_name'])
            ) {
                respond(422, [
                    'success' => false,
                    'message' => 'The uploaded photo could not be read.'
                ]);
            }

            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $photoMimeType = $finfo->file($photo['tmp_name']);

            $allowedMimes = [
                'image/jpeg',
                'image/png',
                'image/webp'
            ];

            if (!in_array($photoMimeType, $allowedMimes, true)) {
                respond(422, [
                    'success' => false,
                    'message' => 'Upload a JPEG, PNG, or WEBP image.'
                ]);
            }

            // Verify that the file is a readable image.
            if (@getimagesize($photo['tmp_name']) === false) {
                respond(422, [
                    'success' => false,
                    'message' => 'The uploaded file is not a valid image.'
                ]);
            }

            $photoData = file_get_contents($photo['tmp_name']);

            if (
                $photoData === false ||
                strlen($photoData) !== $photoSize
            ) {
                throw new RuntimeException(
                    'Unable to read the complete uploaded photo.'
                );
            }
        }
    }

    // =================================================
    // 13. DATABASE CONNECTION
    // =================================================

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database helper did not return a valid PDO connection.'
        );
    }

    // =================================================
    // 14. SAVE INCIDENT AND PHOTO IN ONE TRANSACTION
    // =================================================

    $pdo->beginTransaction();

    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            barangay,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            status,
            reported_at,
            updated_at,
            photo_data,
            photo_mime_type,
            photo_size,
            photo_path
        )
        VALUES (
            :emergency_type,
            :barangay,
            :latitude,
            :longitude,
            :gps_accuracy,
            ST_SetSRID(
                ST_MakePoint(:geom_longitude, :geom_latitude),
                4326
            ),
            :description,
            :persons_affected,
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP,
            :photo_data,
            :photo_mime_type,
            :photo_size,
            NULL
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->bindValue(':emergency_type', $emergencyType);

    $stmt->bindValue(
        ':barangay',
        $barangay !== '' ? $barangay : null,
        $barangay !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL
    );

    $stmt->bindValue(':latitude', $latitude);
    $stmt->bindValue(':longitude', $longitude);

    $stmt->bindValue(
        ':gps_accuracy',
        $accuracy,
        $accuracy === null ? PDO::PARAM_NULL : PDO::PARAM_STR
    );

    $stmt->bindValue(':geom_longitude', $longitude);
    $stmt->bindValue(':geom_latitude', $latitude);
    $stmt->bindValue(':description', $description);
    $stmt->bindValue(':persons_affected', $personsAffected, PDO::PARAM_INT);

    $stmt->bindValue(
        ':photo_data',
        $photoData,
        $photoData === null ? PDO::PARAM_NULL : PDO::PARAM_LOB
    );

    $stmt->bindValue(
        ':photo_mime_type',
        $photoMimeType,
        $photoMimeType === null ? PDO::PARAM_NULL : PDO::PARAM_STR
    );

    $stmt->bindValue(
        ':photo_size',
        $photoSize,
        $photoSize === null ? PDO::PARAM_NULL : PDO::PARAM_INT
    );

    $stmt->execute();

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'The database did not return the newly created incident.'
        );
    }

    $incidentId = (int)$incident['incident_id'];

    // Save a reference indicating that the image is stored in PostgreSQL.
    if ($photoData !== null) {

        $photoPath = 'database://incident/' . $incidentId;

        $updatePhotoPath = $pdo->prepare("
            UPDATE public.emergency_incidents
            SET photo_path = :photo_path
            WHERE incident_id = :incident_id
        ");

        $updatePhotoPath->execute([
            ':photo_path' => $photoPath,
            ':incident_id' => $incidentId
        ]);
    }

    $pdo->commit();

    // =================================================
    // 15. SUCCESS RESPONSE
    // =================================================

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => $incidentId,
        'reported_at' => $incident['reported_at'],
        'photo_saved' => $photoData !== null
    ]);

} catch (Throwable $e) {

    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'MDRRMO create incident API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save the emergency report. Check the Render server logs.'
    ]);
}

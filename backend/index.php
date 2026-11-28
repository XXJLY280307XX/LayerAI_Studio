<?php
declare(strict_types=1);

function respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function request_json(): array
{
    $input = file_get_contents('php://input');
    $data = json_decode($input ?: '', true);
    if (!is_array($data)) {
        respond(400, ['error' => 'Request body must be a JSON object.']);
    }
    return $data;
}

function validate_project(array $data): array
{
    if (!isset($data['name'], $data['document']) || !is_string($data['name']) || !is_array($data['document'])) {
        respond(422, ['error' => 'A project name and document are required.']);
    }
    if (!isset($data['document']['layers']) || !is_array($data['document']['layers'])) {
        respond(422, ['error' => 'The document must contain a layers array.']);
    }
    foreach ($data['document']['layers'] as $layer) {
        if (!is_array($layer) || !isset($layer['id'], $layer['type']) || !in_array($layer['type'], ['image', 'text', 'shape', 'vector'], true)) {
            respond(422, ['error' => 'The document contains an unsupported layer.']);
        }
        if ($layer['type'] === 'vector' && (!isset($layer['path'], $layer['color'], $layer['viewBoxWidth'], $layer['viewBoxHeight']) || !is_string($layer['path']) || strlen($layer['path']) > 1000000 || preg_match('/^[MmHhVvZz0-9.,\\s-]*$/', $layer['path']) !== 1 || !is_string($layer['color']) || preg_match('/^#[0-9a-fA-F]{6}$/', $layer['color']) !== 1 || !is_numeric($layer['viewBoxWidth']) || !is_numeric($layer['viewBoxHeight']) || $layer['viewBoxWidth'] < 1 || $layer['viewBoxWidth'] > 160 || $layer['viewBoxHeight'] < 1 || $layer['viewBoxHeight'] > 160)) {
            respond(422, ['error' => 'The document contains an invalid vector layer.']);
        }
    }
    $name = trim($data['name']);
    if ($name === '' || preg_match('/^.{1,120}$/us', $name) !== 1) {
        respond(422, ['error' => 'Project names must contain 1 to 120 characters.']);
    }
    return [$name, $data['document']];
}

function replicate_json_request(string $url, string $token, ?array $payload = null): array
{
    $handle = curl_init($url);
    $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Prefer: wait=60';
        curl_setopt($handle, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
    }
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $failed = $body === false;
    curl_close($handle);
    if ($failed || $status < 200 || $status >= 300) {
        respond(502, ['error' => 'Replicate could not process the image. Check the API token and model availability.']);
    }
    $result = json_decode($body, true);
    if (!is_array($result)) {
        respond(502, ['error' => 'Replicate returned an invalid response.']);
    }
    return $result;
}

function download_replicate_mask(string $url, int &$remainingBytes): string
{
    $parts = parse_url($url);
    $host = strtolower($parts['host'] ?? '');
    if (($parts['scheme'] ?? '') !== 'https' || ($host !== 'replicate.delivery' && !str_ends_with($host, '.replicate.delivery'))) {
        respond(502, ['error' => 'Replicate returned an unsupported mask URL.']);
    }
    $handle = curl_init($url);
    $bytes = '';
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$bytes, &$remainingBytes): int {
            $length = strlen($chunk);
            if ($length > $remainingBytes) {
                return 0;
            }
            $bytes .= $chunk;
            $remainingBytes -= $length;
            return $length;
        },
    ]);
    $success = curl_exec($handle);
    $contentType = strtolower(strtok((string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE), ';'));
    curl_close($handle);
    if ($success === false || !in_array($contentType, ['image/png', 'image/jpeg', 'image/webp'], true)) {
        respond(502, ['error' => 'Replicate returned an invalid mask image.']);
    }
    return 'data:' . $contentType . ';base64,' . base64_encode($bytes);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (!str_starts_with($path, '/api/')) {
    return false;
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    respond(403, ['error' => 'The API is restricted to local requests until authentication is configured.']);
}

$db = null;
if (str_starts_with($path, '/api/projects') || $path === '/api/health') {
$host = getenv('LAYERAI_DB_HOST') ?: '127.0.0.1';
$port = getenv('LAYERAI_DB_PORT') ?: '3306';
$database = getenv('LAYERAI_DB_NAME') ?: 'layerai_studio';
$username = getenv('LAYERAI_DB_USER');
$password = getenv('LAYERAI_DB_PASSWORD') ?: '';

if ($username === false || $username === '') {
    respond(500, ['error' => 'Configure LAYERAI_DB_USER and LAYERAI_DB_PASSWORD for MySQL.']);
}

try {
    $db = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $db->exec(file_get_contents(__DIR__ . '/schema.sql'));
} catch (Throwable $error) {
    respond(500, ['error' => 'MySQL connection failed. Check the database settings and enable PDO MySQL.']);
}
}

if ($path === '/api/health' && $method === 'GET') {
    respond(200, ['status' => 'ok', 'storage' => 'mysql']);
}

if ($path === '/api/ai/segment' && $method === 'POST') {
    $token = getenv('REPLICATE_API_TOKEN');
    if ($token === false || $token === '') {
        respond(503, ['error' => 'Configure REPLICATE_API_TOKEN before using AI segmentation.']);
    }
    if (!function_exists('curl_init')) {
        respond(503, ['error' => 'Enable the PHP cURL extension before using AI segmentation.']);
    }
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 1400000) {
        respond(413, ['error' => 'AI segmentation accepts images up to 1 MB after resizing.']);
    }
    $request = request_json();
    $imageData = $request['image'] ?? '';
    if (!is_string($imageData) || preg_match('#^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$#', $imageData, $matches) !== 1) {
        respond(422, ['error' => 'Send a PNG, JPEG, or WebP image.']);
    }
    $imageBytes = base64_decode($matches[2], true);
    if ($imageBytes === false || strlen($imageBytes) > 1000000) {
        respond(413, ['error' => 'AI segmentation accepts images up to 1 MB after resizing.']);
    }
    set_time_limit(300);
    $modelVersion = 'fe97b453a6455861e3bac769b441ca1f1086110da7466dbb65cf1eecfd60dc83';
    $prediction = replicate_json_request('https://api.replicate.com/v1/predictions', $token, [
        'version' => $modelVersion,
        'input' => [
            'image' => $imageData,
            'use_m2m' => true,
            'points_per_side' => 32,
            'pred_iou_thresh' => 0.88,
            'stability_score_thresh' => 0.95,
        ],
    ]);
    $deadline = time() + 65;
    while (in_array($prediction['status'] ?? '', ['starting', 'processing'], true) && time() < $deadline) {
        $getUrl = $prediction['urls']['get'] ?? '';
        $parts = parse_url($getUrl);
        if (($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'api.replicate.com') {
            respond(502, ['error' => 'Replicate returned an invalid prediction URL.']);
        }
        sleep(2);
        $prediction = replicate_json_request($getUrl, $token);
    }
    if (($prediction['status'] ?? '') !== 'succeeded') {
        respond(502, ['error' => 'Image segmentation did not finish successfully.']);
    }
    $output = $prediction['output'] ?? [];
    $maskUrls = $output['individual_masks'] ?? [];
    if (!is_array($maskUrls)) {
        respond(502, ['error' => 'Replicate returned an invalid segmentation result.']);
    }
    if (!$maskUrls && is_string($output['combined_mask'] ?? null)) {
        $maskUrls = [$output['combined_mask']];
    }
    $masks = [];
    $remainingBytes = 24000000;
    foreach (array_slice($maskUrls, 0, 12) as $maskUrl) {
        if (is_string($maskUrl)) {
            $masks[] = download_replicate_mask($maskUrl, $remainingBytes);
        }
    }
    respond(200, ['masks' => $masks, 'truncated' => count($maskUrls) > 12]);
}

if ($path === '/api/projects' && $method === 'GET') {
    $rows = $db->query('SELECT id, name, created_at, updated_at FROM projects ORDER BY updated_at DESC')->fetchAll();
    respond(200, ['projects' => $rows]);
}

if ($path === '/api/projects' && $method === 'POST') {
    [$name, $document] = validate_project(request_json());
    $id = bin2hex(random_bytes(16));
    $now = gmdate('Y-m-d H:i:s');
    $statement = $db->prepare('INSERT INTO projects (id, name, data_json, created_at, updated_at) VALUES (:id, :name, :data, :created, :updated)');
    $statement->execute(['id' => $id, 'name' => $name, 'data' => json_encode($document, JSON_THROW_ON_ERROR), 'created' => $now, 'updated' => $now]);
    respond(201, ['id' => $id, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
}

if (preg_match('#^/api/projects/([a-f0-9]{32})$#', $path, $matches)) {
    $id = $matches[1];
    if ($method === 'GET') {
        $statement = $db->prepare('SELECT id, name, data_json, created_at, updated_at FROM projects WHERE id = :id');
        $statement->execute(['id' => $id]);
        $project = $statement->fetch();
        if (!$project) {
            respond(404, ['error' => 'Project not found.']);
        }
        respond(200, ['id' => $project['id'], 'name' => $project['name'], 'document' => json_decode($project['data_json'], true), 'created_at' => $project['created_at'], 'updated_at' => $project['updated_at']]);
    }
    if ($method === 'PUT') {
        [$name, $document] = validate_project(request_json());
        $statement = $db->prepare('UPDATE projects SET name = :name, data_json = :data, updated_at = :updated WHERE id = :id');
        $statement->execute(['name' => $name, 'data' => json_encode($document, JSON_THROW_ON_ERROR), 'updated' => gmdate('Y-m-d H:i:s'), 'id' => $id]);
        if ($statement->rowCount() === 0) {
            $exists = $db->prepare('SELECT 1 FROM projects WHERE id = :id');
            $exists->execute(['id' => $id]);
            if (!$exists->fetchColumn()) {
                respond(404, ['error' => 'Project not found.']);
            }
        }
        respond(200, ['id' => $id, 'name' => $name]);
    }
    if ($method === 'DELETE') {
        $statement = $db->prepare('DELETE FROM projects WHERE id = :id');
        $statement->execute(['id' => $id]);
        if ($statement->rowCount() === 0) {
            respond(404, ['error' => 'Project not found.']);
        }
        respond(200, ['deleted' => true]);
    }
}

respond(404, ['error' => 'Route not found.']);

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
        if (!is_array($layer) || !isset($layer['id'], $layer['type']) || !in_array($layer['type'], ['image', 'text', 'shape'], true)) {
            respond(422, ['error' => 'The document contains an unsupported layer.']);
        }
    }
    $name = trim($data['name']);
    if ($name === '' || preg_match('/^.{1,120}$/us', $name) !== 1) {
        respond(422, ['error' => 'Project names must contain 1 to 120 characters.']);
    }
    return [$name, $data['document']];
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (!str_starts_with($path, '/api/')) {
    return false;
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$host = getenv('LAYERAI_DB_HOST') ?: '127.0.0.1';
$port = getenv('LAYERAI_DB_PORT') ?: '3306';
$database = getenv('LAYERAI_DB_NAME') ?: 'vector_studio_ai';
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

if ($path === '/api/health' && $method === 'GET') {
    respond(200, ['status' => 'ok', 'storage' => 'mysql']);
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

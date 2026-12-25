<?php
declare(strict_types=1);

// Local HTTP fixture. Never proxy requests or use credentials from the environment.
function reply(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit;
}

$root = 'http://' . $_SERVER['HTTP_HOST'] . '/api/v1';
$budget = $root . '/budgets/studio';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
$method = $_SERVER['REQUEST_METHOD'];
if ($path === '/api/v1/openapi.json' && $auth === null) {
    reply(['openapi' => '3.1.1']);
}
if ($auth === 'Bearer redirect' && $path === '/api/v1') {
    header('Location: ' . $budget);
    exit;
}
if (!in_array($auth, ['Bearer reader', 'Bearer bot'], true)) {
    reply(['error' => ['code' => 'invalid_token', 'message' => 'Invalid key']], 401);
}
if ($path === '/api/v1') {
    reply(['version' => 'v1', 'budgets' => [['id' => 'internal']], 'links' => ['budget' => $budget]]);
}
if ($path === '/api/v1/budgets/studio') {
    $data = ['links' => ['self' => $budget, 'tags' => "$budget/tags"]];
    if ($auth === 'Bearer bot') {
        $data['actions']['createTransaction'] = ['method' => 'POST', 'href' => "$budget/transactions"];
    } else {
        $data['links']['transactions'] = "$budget/transactions";
    }
    reply($data);
}

$etag = '"' . str_repeat('a', 64) . '"';
if ($method === 'GET') {
    if ($path === '/api/v1/budgets/studio/tags/t1') {
        $href = "$root/budgets/renamed/tags/t1";
        reply(['id' => 't1', 'version' => '15', 'actions' => [
            'update' => ['method' => 'PATCH', 'href' => $href],
            'delete' => ['method' => 'DELETE', 'href' => $href, 'ifMatch' => $etag],
        ]]);
    }
    if ($path === '/api/v1/budgets/studio/transactions') {
        if (isset($_GET['cursor'])) {
            if ($_SERVER['QUERY_STRING'] !== 'cursor=opaque%2B%2F') {
                reply(['error' => ['code' => 'invalid_parameter', 'message' => 'Cursor changed']], 422);
            }
            reply(['items' => [['id' => 'n2']], 'links' => ['next' => null]]);
        }
        $next = match ($_GET['text'] ?? '') {
            'A & Б' => "$budget/transactions?cursor=opaque%2B%2F",
            'conflict' => "$budget/changed",
            default => 'https://drengi.example.com/api/v1/budgets/studio/transactions',
        };
        reply(['items' => [['id' => 'n1']], 'links' => ['next' => $next]]);
    }
    if ($path === '/api/v1/budgets/studio/changed') {
        reply(['error' => ['code' => 'snapshot_changed', 'message' => 'Changed']], 409);
    }
    if (str_starts_with($path, '/api/v1/budgets/studio/requests/')) {
        reply(['requestId' => basename($path), 'version' => '17', 'action' => 'create', 'transactionId' => 'n1']);
    }
    reply(['error' => ['code' => 'not_found', 'message' => 'Not found']], 404);
}

$id = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
$raw = file_get_contents('php://input');
$receipt = ['requestId' => $id, 'version' => '17'];
if ($method === 'DELETE' && $path === '/api/v1/budgets/renamed/tags/t1'
    && ($_SERVER['HTTP_IF_MATCH'] ?? null) === $etag && $raw === '') {
    reply($receipt + ['action' => 'delete', 'resourceId' => 't1']);
}
if (($_SERVER['CONTENT_TYPE'] ?? '') === 'application/json') {
    $body = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    if ($method === 'POST' && $path === '/api/v1/budgets/studio/transactions' && $auth === 'Bearer bot') {
        reply($receipt + ['action' => 'create', 'transactionId' => 'n1', 'sent' => $body], 201);
    }
    if ($method === 'PATCH' && $path === '/api/v1/budgets/studio/transactions/n1' && $auth === 'Bearer bot') {
        reply($receipt + ['action' => 'edit', 'transactionId' => 'n1', 'sent' => $body]);
    }
    if ($method === 'PATCH' && $path === '/api/v1/budgets/renamed/tags/t1'
        && $body === ['expectedVersion' => '15', 'hidden' => true]) {
        reply($receipt + ['action' => 'edit', 'resourceId' => 't1']);
    }
}
reply(['error' => ['code' => 'invalid_parameter', 'message' => 'Unexpected request']], 422);

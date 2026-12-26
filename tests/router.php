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
if ($path === '/api/v1/openapi.json' && $auth === null && $method === 'GET'
    && !isset($_SERVER['HTTP_IDEMPOTENCY_KEY']) && !isset($_SERVER['HTTP_IF_MATCH'])
    && !isset($_SERVER['CONTENT_TYPE']) && file_get_contents('php://input') === '') {
    reply(['openapi' => '3.1.1']);
}
if ($auth === 'Bearer redirect' && $path === '/api/v1') {
    header('Location: ' . $budget);
    exit;
}
if ($auth === 'Bearer missing-root') {
    reply(['error' => ['code' => 'not_found', 'message' => 'Root unavailable']], 404);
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
        $data['links']['accounts'] = "$budget/accounts";
        $data['links']['categories'] = "$budget/categories";
        $data['links']['sources'] = "$budget/sources";
        $data['links']['icons'] = "$budget/icons";
        $data['actions']['createIcon'] = ['method' => 'POST', 'href' => "$budget/icons"];
        $data['actions']['createAccount'] = ['method' => 'POST', 'href' => "$budget/accounts"];
    }
    reply($data);
}

$etag = '"' . str_repeat('a', 64) . '"';
if ($method === 'GET') {
    if ($path === '/api/v1/budgets/studio/tags') {
        reply(['links' => ['self' => "$budget/tags"]]);
    }
    if ($path === '/api/v1/budgets/studio/categories') {
        reply(['items' => [['name' => 'Food']]]);
    }
    if ($path === '/api/v1/budgets/studio/sources') {
        reply(['items' => [['id' => 's1'], ['id' => 's1']]]);
    }
    if ($path === '/api/v1/budgets/studio/tags/wrong') {
        reply(['id' => 'someone-else']);
    }
    if ($path === '/api/v1/budgets/studio/loop') {
        $next = (int) $_GET['page'] % 3 + 1;
        reply(['items' => [], 'links' => ['next' => "$budget/loop?page=$next"]]);
    }
    $icon = ['id' => 'i1', 'createdAt' => null, 'links' => ['self' => "$budget/icons/i1"]];
    $icon['version'] = '16';
    $icon['actions'] = [
        'update' => ['method' => 'PATCH', 'href' => "$budget/icons/i1"],
        'delete' => ['method' => 'DELETE', 'href' => "$budget/icons/i1", 'ifMatch' => $etag],
    ];
    $icon['url'] = 'https://drengi.example.com/icons/example.png';
    $inline = $icon;
    $inline['url'] = 'data:image/png;base64,iVBORw0KGgo=';
    $inline['links']['self'] .= '?format=data';
    if ($path === '/api/v1/budgets/studio/icons') {
        if ($_GET === ['format' => 'url']) {
            reply(['items' => [$icon]]);
        }
        if (($_GET['ids'] ?? '') === 'i1,missing,i1' && ($_GET['format'] ?? '') === 'data') {
            reply(['items' => [$inline]]);
        }
    }
    if ($path === '/api/v1/budgets/studio/icons/i1') {
        reply($_GET === ['format' => 'data'] ? $inline : $icon);
    }
    if ($path === '/api/v1/budgets/studio/accounts' || $path === '/api/v1/budgets/studio/accounts/card') {
        $card = ['id' => 'card', 'name' => 'Карта', 'version' => '16', 'description' => "Билеты\nОтель",
            'actions' => ['update' => ['method' => 'PATCH', 'href' => "$budget/accounts/card"]]];
        $card += match ($_GET) {
            [] => ['iconId' => 'i1'],
            ['icon' => 'url'] => ['icon' => $icon],
            ['icon' => 'data'] => ['icon' => $inline],
            default => reply(['error' => ['code' => 'invalid_parameter', 'message' => 'Unexpected query']], 422),
        };
        reply(basename($path) === 'card' ? $card : ['items' => [$card]]);
    }
    if ($path === '/api/v1/budgets/studio/tags/t1') {
        $href = "$root/budgets/renamed/tags/t1";
        reply(['id' => 't1', 'version' => '15', 'actions' => [
            'update' => ['method' => 'PATCH', 'href' => $href],
            'delete' => ['method' => 'DELETE', 'href' => $href, 'ifMatch' => $etag],
        ]]);
    }
    if ($path === '/api/v1/budgets/studio/transactions/n1' && $_GET === ['timeDetails' => 'true']) {
        reply(['id' => 'n1', 'lines' => [['recordedZone' => 'Europe/Berlin']]]);
    }
    if ($path === '/api/v1/budgets/studio/transactions') {
        $row = ['id' => isset($_GET['cursor']) ? 'n2' : 'n1', 'type' => 'transfer', 'version' => '17',
            'lines' => [['matched' => false, 'role' => 'from'], ['matched' => true, 'role' => 'to']]];
        if (isset($_GET['timeBasis']) || ($_GET['cursor'] ?? '') === 'more') {
            $more = isset($_GET['cursor']);
            reply(['items' => [$row], 'query' => $_GET,
                'links' => ['next' => $more ? null : "$budget/transactions?cursor=more"]]);
        }
        if (($_GET['text'] ?? '') === 'missing-flag') {
            unset($row['lines'][0]['matched']);
            reply(['items' => [$row], 'links' => ['next' => null]]);
        }
        if (($_GET['text'] ?? '') === 'missing-lines') {
            unset($row['lines']);
            reply(['items' => [$row], 'links' => ['next' => null]]);
        }
        if (isset($_GET['cursor'])) {
            if ($_SERVER['QUERY_STRING'] !== 'cursor=opaque%2B%2F') {
                reply(['error' => ['code' => 'invalid_parameter', 'message' => 'Cursor changed']], 422);
            }
            reply(['items' => [$row], 'links' => ['next' => null]]);
        }
        $next = match ($_GET['text'] ?? '') {
            'A & Б' => "$budget/transactions?cursor=opaque%2B%2F",
            'conflict' => "$budget/changed",
            default => 'https://drengi.example.com/api/v1/budgets/studio/transactions',
        };
        reply(['items' => [$row], 'links' => ['next' => $next]]);
    }
    if ($path === '/api/v1/budgets/studio/changed') {
        reply(['error' => ['code' => 'snapshot_changed', 'message' => 'Changed']], 409);
    }
    if (str_starts_with($path, '/api/v1/budgets/studio/requests/')) {
        $id = basename($path);
        $result = match ($id) {
            '00000000-0000-4000-8000-000000000001' => ['action' => 'timeChange', 'operations' => 2],
            '00000000-0000-4000-8000-000000000002' => ['action' => 'timeChange', 'operations' => '2'],
            '00000000-0000-4000-8000-000000000003' => ['action' => 'create', 'transactionId' => false],
            '00000000-0000-4000-8000-000000000004' => ['action' => 'create', 'transactionId' => ' '],
            default => ['action' => 'create', 'transactionId' => 'n1'],
        };
        reply(['requestId' => $id, 'version' => '17'] + $result);
    }
    reply(['error' => ['code' => 'not_found', 'message' => 'Not found']], 404);
}

$id = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
$raw = file_get_contents('php://input');
$receipt = ['requestId' => $id, 'version' => '17'];
if ($method === 'DELETE' && $path === '/api/v1/budgets/studio/icons/i1'
    && ($_SERVER['HTTP_IF_MATCH'] ?? null) === $etag && $raw === '') {
    reply(['error' => ['code' => 'catalog_in_use', 'message' => 'In use', 'accountIds' => ['card'], 'folderIds' => []]], 409);
}
if ($method === 'DELETE' && $path === '/api/v1/budgets/renamed/tags/t1'
    && ($_SERVER['HTTP_IF_MATCH'] ?? null) === $etag && $raw === '') {
    reply($receipt + ['action' => 'delete', 'resource' => 'tags', 'resourceId' => 't1']);
}
if (($_SERVER['CONTENT_TYPE'] ?? '') === 'application/json') {
    $body = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    if ($method === 'POST' && $path === '/api/v1/budgets/studio/time-changes/preview'
        && !isset($_SERVER['HTTP_IDEMPOTENCY_KEY'])) {
        reply(['items' => [['id' => 'n1']], 'previewToken' => 'preview', 'nextOffset' => $body['offset'] ?? null]);
    }
    if ($method === 'POST' && $path === '/api/v1/budgets/studio/time-changes'
        && $body === ['undoVersion' => '16', 'previewToken' => 'preview'] && $id !== '') {
        reply($receipt + ['action' => 'timeChange', 'operations' => 1]);
    }
    if ($method === 'POST' && $path === '/api/v1/budgets/studio/icons'
        && $body === ['url' => 'data:image/png;base64,iVBORw0KGgo=']) {
        reply($receipt + ['action' => 'create', 'resource' => 'icons', 'resourceId' => 'i2'], 201);
    }
    if ($method === 'PATCH' && $path === '/api/v1/budgets/studio/icons/i1'
        && $body === ['expectedVersion' => '16', 'resetUrl' => true]) {
        reply($receipt + ['action' => 'edit', 'resource' => 'icons', 'resourceId' => 'i1']);
    }
    if ($method === 'POST' && $path === '/api/v1/budgets/studio/accounts' && !$_GET
        && $body === ['name' => 'Карта', 'description' => "Билеты\nОтель"]) {
        reply($receipt + ['action' => 'create', 'resource' => 'accounts', 'resourceId' => 'card'], 201);
    }
    if ($method === 'PATCH' && $path === '/api/v1/budgets/studio/accounts/card' && !$_GET
        && $body === ['expectedVersion' => '16', 'description' => '']) {
        reply($receipt + ['action' => 'edit', 'resource' => 'accounts', 'resourceId' => 'card']);
    }
    if ($method === 'POST' && $path === '/api/v1/budgets/studio/transactions' && $auth === 'Bearer bot') {
        if (($body['reason'] ?? '') === 'wrong receipt') {
            reply($receipt + ['action' => 'delete', 'resource' => 'icons', 'resourceId' => 'i1']);
        }
        if (($body['reason'] ?? '') === 'wrong action') {
            reply($receipt + ['action' => 'edit', 'transactionId' => 'n1']);
        }
        reply($receipt + ['action' => 'create', 'transactionId' => 'n1', 'sent' => $body], 201);
    }
    if ($method === 'PATCH' && $path === '/api/v1/budgets/studio/transactions/n1' && $auth === 'Bearer bot') {
        reply($receipt + ['action' => 'edit', 'transactionId' => 'n1', 'sent' => $body]);
    }
    if ($method === 'PATCH' && $path === '/api/v1/budgets/renamed/tags/t1'
        && $body === ['expectedVersion' => '15', 'hidden' => true]) {
        reply($receipt + ['action' => 'edit', 'resource' => 'tags', 'resourceId' => 't1']);
    }
}
reply(['error' => ['code' => 'invalid_parameter', 'message' => 'Unexpected request']], 422);

<?php
declare(strict_types=1);

namespace Drengi\Sdk;

use DateTimeImmutable;
use DateTimeZone;

require __DIR__ . '/bootstrap.php';

// Forward every SDK call to cURL. Only count successful routes and new connections.
function curl_exec(\CurlHandle $curl): string|bool
{
    global $routes, $connections;
    $result = \curl_exec($curl);
    $connections += curl_getinfo($curl, CURLINFO_NUM_CONNECTS);
    if (in_array(curl_getinfo($curl, CURLINFO_RESPONSE_CODE), [200, 201], true)) {
        $method = curl_getinfo($curl, CURLINFO_EFFECTIVE_METHOD);
        $path = parse_url(curl_getinfo($curl, CURLINFO_EFFECTIVE_URL), PHP_URL_PATH);
        $path = preg_replace('~/budgets/[^/]+~', '/budgets/{budget}', $path);
        $path = preg_replace('~/(accounts|icons|assets|categories|sources|tags|transactions|requests)/[^/]+~', '/$1/{id}', $path);
        $routes["$method $path"] = true;
    }
    return $result;
}

function expectApi(string $code, \Closure $call): ApiException
{
    $error = fails(ApiException::class, $call);
    check($error->errorCode === $code);
    return $error;
}

$url = getenv('SDK_URL');
check(is_string($url) && preg_match('~^http://127\.0\.0\.1:\d+$~D', $url) === 1);
$routes = [];
$connections = 0;
$client = new Client($url, getenv('SDK_TOKEN'));
$bot = new Client($url, getenv('SDK_BOT_TOKEN'));
check($client->root()['version'] === 'v1');
check($client->budgets()[0]['id'] === 'personal');
$schema = $client->openApi();
check($schema['info']['version'] === 'v1');
$budget = $client->budget();
check($budget['id'] === 'personal' && $budget['name'] === 'SDK smoke');
$accounts = $client->accounts();
check($accounts->indexed()['cash']['id'] === 'cash');
check(count($client->instruments()) > 0 && count($client->authors()) > 0);
$tx = $client->transactions();
check($tx->list() === [] && $client->tags()->find('missing') === null);
echo "OK discovery and empty journal\n";

$time = new DateTimeImmutable('2026-03-12 17:12:53', new DateTimeZone('Europe/Berlin'));
$uuid = Client::requestId();
$note = Transactions::plainNote('Code [example]');
$submit = fn() => $bot->transactions()->createExpense('cash', null, '12.30', 'eur', $time, $uuid, $note);
$receipt = $submit();
check(!isset($receipt['links']['transaction']) && !$receipt['replayed']);
check($submit()['replayed'] === true);
check($bot->requestStatus($uuid)['transactionId'] === $receipt['transactionId']);
expectApi('not_found', fn() => $client->requestStatus($uuid));
expectApi('insufficient_scope', fn() => $bot->transactions()->list());
expectApi('idempotency_conflict', fn() => $bot->transactions()->createExpense('cash', null, '11.00', 'eur', $time, $uuid));
$record = $tx->get($receipt['transactionId']);
$line = $record['lines'][0];
check($line['minor'] === '-1230' && $line['occurredAt'] === '2026-03-12T16:12:53Z');
check($client->categories()->get($line['categoryId'])['isDefault'] && $line['note'] === 'Code ［example］');
$patch = [['id' => $line['id'], 'note' => 'Edited']];
check($tx->update($record, $patch, Client::requestId())['action'] === 'edit');
expectApi('version_conflict', fn() => $tx->update($record, $patch, Client::requestId()));
$updated = $tx->get($receipt['transactionId']);
check($updated['lines'][0]['note'] === 'Edited');
check($tx->void($updated, 'Test', Client::requestId())['action'] === 'void');
expectApi('not_found', fn() => $tx->get($receipt['transactionId']));
echo "OK limited key, replay, receipts, edit, conflict and void\n";

$transfer = $tx->createTransfer('cash', 'card', '1.23', 'eur', $time, Client::requestId());
$income = $tx->createIncome('card', null, '3.21', 'eur', $time, Client::requestId());
$source = $tx->get($income['transactionId'])['lines'][0]['sourceId'];
check($client->sources()->get($source)['isDefault']);
$tx->createExchange('card', '1', 'eur', '1.10', 'usd', $time, Client::requestId());
$tx->createIncome('cash', $source, '90071992.54740993', 'btc', $time, Client::requestId());
$query = new TransactionQuery(limit: 1);
$first = $tx->page($query);
check($first['items'][0]['lines'][0]['minor'] === '9007199254740993');
check(count($tx->list($query)) === 4);
check(count($tx->list(TransactionQuery::forDateRange($time, $time, 'card', 'eur'))) === 3);
$filter = new TransactionQuery(account: 'cash', type: 'transfer');
check(count($tx->list($filter)[0]['lines']) === 2);
$matches = iterator_to_array($tx->matchedLines($filter));
check(count($matches) === 1 && $matches[0]['minor'] === '-123' && $matches[0]['transactionId'] === $transfer['transactionId']);
$lines = array_map(fn($amount) => [
    'type' => 'expense', 'occurredAt' => $time->format(DATE_ATOM), 'accountId' => 'card',
    'amount' => $amount, 'assetId' => 'eur', 'categoryId' => 'food',
], ['-0.01', '-0.02']);
$tx->create($lines, Client::requestId());
expectApi('snapshot_changed', fn() => iterator_to_array($client->pages($first)));
$before = $connections;
check(count($tx->list($query)) === 5);
echo 'OK 5 journal pages, new connections: ', $connections - $before, "\n";
check($client->balances(date: '2026-03-12', account: 'card', target: 'eur')['items'] !== []);
check($client->summary(from: '2026-03-12', to: '2026-03-12')['items'] !== []);
check(isset($client->rates('2026-03-12')['items']));
$statement = $client->statement('card', '2026-03-12', '2026-03-12', 'eur', limit: 1);
check(iterator_count($client->pages($statement)) === 5);
check(iterator_count($client->pages($client->changes($budget['revision'], 2))) >= 3);
echo "OK precision, matched lines, snapshot, reports, statement and changes\n";

$start = new DateTimeImmutable('2026-04-22 09:15:00', new DateTimeZone('Europe/Berlin'));
$middle = $start->modify('+1 second');
$end = $middle->modify('+1 second');
$a = $tx->createExpense('cash', 'food', '1.00', 'eur', $start, Client::requestId())['transactionId'];
$b = $tx->createExpense('cash', 'food', '2.00', 'eur', $middle, Client::requestId())['transactionId'];
foreach (['instant', 'wall'] as $basis) {
    $left = TransactionQuery::forInterval($start, $middle, timeBasis: $basis, timeDetails: true,
        recordedZone: 'Europe/Berlin', recordedOffset: '+02:00');
    $rows = $tx->list($left);
    check(array_column($rows, 'id') === [$a] && $rows[0]['lines'][0]['wall'] === '2026-04-22T09:15:00');
    check(array_column($tx->list(TransactionQuery::forInterval($middle, $end, timeBasis: $basis)), 'id') === [$b]);
}
$plan = ['timezone' => 'Europe/Berlin', 'rules' => []];
foreach ([$a, $b] as $id) {
    $plan['rules'][] = ['id' => $id, 'expectedVersion' => $tx->get($id)['version'],
        'mode' => 'keepInstant', 'targetZone' => 'Europe/London'];
}
$preview = $tx->previewTimeChange($plan + ['limit' => 1]);
check($preview['counts']['change'] === 2 && $preview['nextOffset'] === 1);
$confirmed = $plan + ['previewToken' => $preview['previewToken']];
$last = $tx->previewTimeChange($confirmed + ['offset' => $preview['nextOffset']]);
check($last['nextOffset'] === null && $last['items'][0]['id'] !== $preview['items'][0]['id']);
$uuid = Client::requestId();
$changed = $tx->applyTimeChange($confirmed, $uuid);
check($changed['operations'] === 2 && $tx->applyTimeChange($confirmed, $uuid)['replayed']);
check($client->requestStatus($uuid)['operations'] === 2);
check($tx->get($a, timeDetails: true)['lines'][0]['recordedZone'] === 'Europe/London');
$undo = ['undoVersion' => $changed['version']];
$tx->applyTimeChange($undo + ['previewToken' => $tx->previewTimeChange($undo)['previewToken']], Client::requestId());
check($tx->get($a, timeDetails: true)['lines'][0]['recordedZone'] === 'Europe/Berlin');
echo "OK adjacent intervals, paged preview, time change, replay, status and undo\n";

foreach (['accounts', 'assets', 'categories', 'sources', 'tags'] as $name) {
    $catalog = $client->$name();
    $before = count($catalog->list());
    $make = fn(string $code) => $catalog->create(
        ['name' => 'Test ' . $code] + ($name === 'assets' ? ['code' => $code, 'scale' => 2] : []),
        Client::requestId(),
    )['resourceId'];
    $id = $make('ZZ1');
    $copy = $make('ZZ2');
    $row = $catalog->get($id);
    check($catalog->update($row, ['name' => 'Changed'], Client::requestId())['action'] === 'edit');
    expectApi('version_conflict', fn() => $catalog->delete($row, Client::requestId()));
    $preview = $catalog->previewMerge($copy, $id);
    check($catalog->merge($preview, Client::requestId())['targetId'] === $id);
    check($catalog->delete($catalog->get($id), Client::requestId())['action'] === 'delete');
    check(count($catalog->list()) === $before);
    echo "OK $name CRUD and merge\n";
}

// Two one-pixel PNGs, red and green.
$red = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC';
$green = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNg+M8AAAICAQB7CYF4AAAAAElFTkSuQmCC';
$id = $client->createIcon(['url' => $red], Client::requestId())['resourceId'];
$icon = $client->icon($id);
$original = $client->icons([$id], format: 'data')[0]['url'];
$client->updateIcon($icon, ['url' => $green], Client::requestId());
$replacement = $client->icon($id);
check($replacement['url'] === $icon['url'] && $client->icon($id, 'data')['url'] !== $original);
$client->updateIcon($replacement, ['resetUrl' => true], Client::requestId());
$free = $client->icon($id);
check($free['url'] !== $icon['url']);
$accounts->update($accounts->get('card'), ['iconId' => $id, 'description' => 'Travel'], Client::requestId());
$card = $client->accounts(icon: 'data')->get('card');
check($card['icon']['id'] === $id && $card['description'] === 'Travel');
$error = expectApi('catalog_in_use', fn() => $client->deleteIcon($free, Client::requestId()));
check($error->details['accountIds'] === ['card'] && $error->details['folderIds'] === []);
$accounts->update($accounts->get('card'), ['iconId' => null], Client::requestId());
$deleted = $client->deleteIcon($client->icon($id), Client::requestId());
check($client->requestStatus($deleted['requestId'])['action'] === 'delete');
expectApi('not_found', fn() => $client->icon($id));
echo "OK icon upload, replacement, URL rotation, dependencies and deletion\n";

$expected = [];
foreach ($schema['paths'] as $path => $operations) {
    foreach (array_intersect_key($operations, array_flip(['get', 'post', 'put', 'patch', 'delete', 'options', 'head', 'trace'])) as $method => $op) {
        $key = strtoupper($method) . ' ' . $path;
        if ($key !== 'GET /icons/{token}.png') {
            $expected[$key] = true;
        }
    }
}
$diff = array_diff_key($expected, $routes) + array_diff_key($routes, $expected);
if ($diff) {
    throw new \RuntimeException('OpenAPI route mismatch: ' . implode(', ', array_keys($diff)));
}
$filters = [];
foreach ($schema['paths']['/api/v1/budgets/{budget}/transactions']['get']['parameters'] as $param) {
    if (isset($param['$ref'])) {
        $param = $schema['components']['parameters'][basename($param['$ref'])];
    }
    if ($param['in'] === 'query') {
        $filters[$param['name']] = true;
    }
}
$supported = (array) new TransactionQuery() + ['cursor' => null]; // pages() follows links.next.
$diff = array_diff_key($filters, $supported) + array_diff_key($supported, $filters);
if ($diff) {
    throw new \RuntimeException('OpenAPI transaction parameter mismatch: ' . implode(', ', array_keys($diff)));
}
echo 'OK ', count($routes), ' API v1 routes and ', count($filters), " journal parameters\n";

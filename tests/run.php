<?php
declare(strict_types=1);

use Drengi\Sdk\ApiException;
use Drengi\Sdk\Client;
use Drengi\Sdk\TransactionQuery;
use Drengi\Sdk\Transactions;
use Drengi\Sdk\TransportException;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

function check(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('Check failed at line ' . debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
    }
}

/**
 * @template E of Throwable
 * @param class-string<E> $class
 * @return E
 */
function fails(string $class, Closure $call): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return $e;
        }
        throw $e;
    }
    throw new RuntimeException("Expected $class.");
}

$domain = 'drengi.example.com';
check(!str_contains(print_r(new Client($domain, 'fake_token'), true), 'fake_token'));
foreach (["http://$domain", "https://user@$domain", "$domain/path", "$domain?query", "$domain#fragment"] as $bad) {
    fails(InvalidArgumentException::class, fn() => new Client($bad, 'reader'));
}
fails(InvalidArgumentException::class, fn() => new Client($domain, "key\r\nInjected: 1"));
$start = new DateTimeImmutable('2026-03-29T00:00:00Z');
$end = new DateTimeImmutable('2026-03-30T01:00:00+02:00');
$query = TransactionQuery::forDateRange($start, $end);
check($query->timezone === 'UTC' && $query->to === '2026-03-29');
fails(InvalidArgumentException::class, fn() => TransactionQuery::forDateRange($end, $end));

$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:0', __DIR__ . '/router.php'], [2 => ['pipe', 'w']], $pipes);
try {
    $line = fgets($pipes[2]);
    if (!preg_match('~http://127\.0\.0\.1:\d+~', (string) $line, $match)) {
        throw new RuntimeException("Could not start PHP test server. $line");
    }
    $url = $match[0];
    $client = new Client($url, 'reader');
    check($client->openApi()['openapi'] === '3.1.1');
    $error = fails(ApiException::class, fn() => (new Client($url, 'invalid'))->root());
    check($error->status === 401 && $error->errorCode === 'invalid_token');
    $redirect = fails(TransportException::class, fn() => (new Client($url, 'redirect'))->root());
    check($redirect->getCode() === 302);

    $tx = $client->transactions();
    $items = $tx->list(new TransactionQuery(text: 'A & Б', limit: 1));
    check(array_column($items, 'id') === ['n1', 'n2']);
    $from = new DateTimeImmutable('2026-10-25T02:30:00+02:00');
    $before = new DateTimeImmutable('2026-10-25T02:30:00+01:00');
    $range = TransactionQuery::forInterval($from, $before, account: 'card', timeDetails: true,
        recordedZone: 'Europe/Berlin,unnamed', recordedOffset: '+02:00');
    $params = $tx->page($range)['query'];
    check($params['fromAt'] === $from->format(DATE_ATOM) && $params['beforeAt'] === $before->format(DATE_ATOM));
    check($params['timeBasis'] === 'instant' && $params['timeDetails'] === 'true' && $params['account'] === 'card');
    check($params['recordedOffset'] === '+02:00' && $params['recordedZone'] === 'Europe/Berlin,unnamed');
    $lines = iterator_to_array($tx->matchedLines($range));
    check(array_column($lines, 'transactionId') === ['n1', 'n2'] && array_column($lines, 'role') === ['to', 'to']);
    check($lines[0]['transactionType'] === 'transfer');
    check($tx->get('n1', timeDetails: true)['lines'][0]['recordedZone'] === 'Europe/Berlin');
    $wall = TransactionQuery::forInterval($from, $from->modify('+1 second'), timeBasis: 'wall');
    $params = $tx->page($wall)['query'];
    check($params['beforeAt'] === '2026-10-25T02:30:01' && !isset($params['timeDetails']));
    fails(InvalidArgumentException::class, fn() => TransactionQuery::forInterval($from, $before, timeBasis: 'wall'));
    fails(InvalidArgumentException::class, fn() => TransactionQuery::forInterval($before, $from));
    fails(InvalidArgumentException::class, fn() => new TransactionQuery(from: '2026-04-01', timeBasis: 'instant'));
    fails(TransportException::class, fn() => iterator_to_array($tx->matchedLines(new TransactionQuery(text: 'missing-flag'))));
    $error = fails(ApiException::class, fn() => $tx->list(new TransactionQuery(text: 'conflict')));
    check($error->status === 409 && $error->errorCode === 'snapshot_changed');
    $error = fails(TransportException::class, fn() => $tx->list());
    check($error->getMessage() === 'Untrusted API link.');

    $bot = new Client($url, 'bot');
    $id = Client::requestId();
    check((bool) preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $id));
    $write = $bot->transactions();
    $local = $end->setTimezone(new DateTimeZone('Europe/Podgorica'));
    $receipt = $write->createExpense('cash', 'food', '90071992.54740993', 'btc', $local, $id, 'Обед');
    check($receipt['sent']['timezone'] === 'Europe/Podgorica');
    $line = $receipt['sent']['lines'][0];
    check($receipt['requestId'] === $id && $line['amount'] === '-90071992.54740993');
    check($line['occurredAt'] === '2026-03-30T01:00:00+02:00' && $line['categoryId'] === 'food');
    check($bot->requestStatus($id)['transactionId'] === $receipt['transactionId']);
    check($bot->requestStatus('00000000-0000-4000-8000-000000000001')['operations'] === 2);
    fails(TransportException::class, fn() => $bot->requestStatus('00000000-0000-4000-8000-000000000002'));
    fails(TransportException::class, fn() => $bot->requestStatus('00000000-0000-4000-8000-000000000003'));
    fails(TransportException::class, fn() => $write->create([$line], Client::requestId(), 'wrong receipt'));
    check($bot->openApi()['openapi'] === '3.1.1');
    $transfer = $write->createTransfer('cash', 'card', '1.50', 'eur', $start, Client::requestId());
    check(array_column($transfer['sent']['lines'], 'amount') === ['-1.50', '1.50']);
    check($transfer['sent']['timezone'] === 'UTC');
    $exchange = $write->createExchange('cash', '1', 'eur', '1.1', 'usd', $local, Client::requestId());
    check($exchange['sent']['timezone'] === 'Europe/Podgorica');
    $income = $write->createIncome('cash', 'salary', '1', 'eur', $local, Client::requestId());
    check($income['sent']['timezone'] === 'Europe/Podgorica');
    $note = Transactions::plainNote('POS [ticket [42]]');
    check($note === 'POS ［ticket ［42］］' && Transactions::plainNote($note) === $note);
    $expense = $write->createExpense('cash', null, '1', 'eur', $local, Client::requestId(), $note, ['t1']);
    $sent = $expense['sent']['lines'][0];
    check(!array_key_exists('categoryId', $sent) && $sent['note'] === $note && $sent['tagIds'] === ['t1']);
    $income = $write->createIncome('cash', null, '1', 'eur', $local, Client::requestId(), '[tag]');
    check(!array_key_exists('sourceId', $income['sent']['lines'][0]) && $income['sent']['lines'][0]['note'] === '[tag]');
    fails(InvalidArgumentException::class, fn() => $write->create([4 => $line], Client::requestId()));
    fails(InvalidArgumentException::class, fn() => $write->create([['tagIds' => [2 => 't1']]], Client::requestId()));
    fails(InvalidArgumentException::class, fn() => $write->create(array_fill(0, 151, $line), Client::requestId()));
    foreach (['GMT', 'Etc/UTC'] as $alias) {
        $gmt = $start->setTimezone(new DateTimeZone($alias));
        check(TransactionQuery::forDateRange($gmt, $gmt)->timezone === 'UTC');
        check($write->createIncome('cash', 'salary', '1', 'eur', $gmt, Client::requestId())['sent']['timezone'] === 'UTC');
    }
    $fixed = $write->createExpense('cash', 'food', '1', 'eur', $end, Client::requestId())['sent'];
    check(!array_key_exists('timezone', $fixed) && $fixed['lines'][0]['occurredAt'] === '2026-03-30T01:00:00+02:00');
    $raw = $write->create([$line], Client::requestId())['sent'];
    check(!array_key_exists('timezone', $raw) && $raw['lines'] === [$line]);
    fails(InvalidArgumentException::class, fn() => $write->create([$line], $id, timezone: '+02:00'));
    $utcOffset = new DateTimeImmutable('2026-03-29T00:00:00+00:00');
    $zero = $write->createIncome('cash', 'salary', '1', 'eur', $utcOffset, Client::requestId())['sent'];
    check(!array_key_exists('timezone', $zero) && $zero['lines'][0]['occurredAt'] === '2026-03-29T00:00:00+00:00');
    $west = new DateTimeImmutable('2026-12-23T23:41:17-03:30');
    $pair = $write->createTransfer('cash', 'card', '1', 'eur', $west, Client::requestId())['sent'];
    check(!array_key_exists('timezone', $pair) && array_column($pair['lines'], 'occurredAt') === array_fill(0, 2, '2026-12-23T23:41:17-03:30'));
    foreach (['+02:00', '+01:00'] as $offset) {
        $text = '2026-10-25T02:30:00' . $offset;
        $fold = (new DateTimeImmutable($text))->setTimezone(new DateTimeZone('Europe/Podgorica'));
        $sent = $write->createExpense('cash', 'food', '1', 'eur', $fold, Client::requestId())['sent'];
        check($sent['timezone'] === 'Europe/Podgorica' && $sent['lines'][0]['occurredAt'] === $text);
    }
    $line['occurredAt'] = '2026-03-30T01:00:00';
    $auto = $write->create([$line], Client::requestId());
    check(!array_key_exists('timezone', $auto['sent']) && $auto['sent']['lines'] === [$line]);
    $tx = ['id' => 'n1', 'version' => '17', 'actions' => ['update' => [
        'method' => 'PATCH', 'href' => $url . '/api/v1/budgets/studio/transactions/n1',
    ]]];
    $patch = [['id' => '7', 'occurredAt' => '2026-10-25T02:30:00+01:00']];
    $fixedEdit = $write->update($tx, $patch, Client::requestId())['sent'];
    check(!array_key_exists('timezone', $fixedEdit) && $fixedEdit['lines'] === $patch);
    $edit = $write->update($tx, $patch, Client::requestId(), timezone: 'Europe/Podgorica');
    check($edit['sent']['timezone'] === 'Europe/Podgorica' && $edit['sent']['lines'] === $patch);
    check($edit['sent']['expectedVersion'] === '17');
    fails(InvalidArgumentException::class, fn() => $bot->requestStatus('bad'));
    fails(InvalidArgumentException::class, fn() => $write->create([], "bad\r\nX: header"));
    fails(InvalidArgumentException::class, fn() => $write->createIncome('a', 's', '0.00', 'eur', $start, $id));

    $accounts = $client->accounts();
    $fields = ['name' => 'Карта', 'description' => "Билеты\nОтель"];
    $created = $accounts->create($fields, Client::requestId());
    $card = $accounts->get($created['resourceId']);
    check($card['description'] === $fields['description'] && $card['iconId'] === 'i1' && !isset($card['icon']));
    $icon = $client->icon($card['iconId']);
    check($client->icons() === [$icon] && str_ends_with($icon['url'], '.png'));
    $inline = $client->icon('i1', format: 'data');
    check(str_starts_with($inline['url'], 'data:image/png;base64,'));
    check($client->icons(['i1', 'missing', 'i1'], format: 'data') === [$inline]);
    $listed = $client->accounts(icon: 'url')->list()[0];
    check($listed['icon'] === $icon && !array_key_exists('iconId', $listed));
    $expanded = $client->accounts(icon: 'data');
    check($expanded->find('card')['icon'] === $inline && $expanded->find('missing') === null);
    check($expanded->update($listed, ['description' => ''], Client::requestId())['action'] === 'edit');
    check($accounts->list()[0] === $card);
    check($accounts->indexed() === ['card' => $card]);
    check(fails(ApiException::class, fn() => $client->icon('missing'))->status === 404);
    check(fails(ApiException::class, fn() => $bot->icons())->errorCode === 'insufficient_scope');
    foreach ([[], ['i1,i2'], array_fill(0, 101, 'i1')] as $ids) {
        fails(InvalidArgumentException::class, fn() => $client->icons($ids));
    }
    fails(InvalidArgumentException::class, fn() => $client->icon('../i1'));
    check($client->createIcon(['url' => $inline['url']], Client::requestId())['resourceId'] === 'i2');
    check($client->updateIcon($icon, ['resetUrl' => true], Client::requestId())['action'] === 'edit');
    fails(LogicException::class, fn() => $client->updateIcon(['id' => 'i1'], ['resetUrl' => true], Client::requestId()));
    $busy = fails(ApiException::class, fn() => $client->deleteIcon($icon, Client::requestId()));
    check($busy->status === 409 && $busy->errorCode === 'catalog_in_use');
    check($busy->details === ['accountIds' => ['card'], 'folderIds' => []]);

    $journal = $client->transactions();
    $undo = ['undoVersion' => '16'];
    $preview = $journal->previewTimeChange($undo);
    check($preview['items'][0]['id'] === 'n1' && $preview['nextOffset'] === null);
    $plan = $undo + ['previewToken' => $preview['previewToken']];
    fails(TransportException::class, fn() => $journal->previewTimeChange($plan + ['offset' => 1]));
    fails(InvalidArgumentException::class, fn() => $journal->applyTimeChange($undo, Client::requestId()));
    $change = $journal->applyTimeChange($plan, Client::requestId());
    check($change['action'] === 'timeChange' && $change['operations'] === 1);

    $tags = $client->tags();
    fails(TransportException::class, fn() => $tags->list());
    fails(TransportException::class, fn() => $tags->get('wrong'));
    fails(ApiException::class, fn() => (new Client($url, 'missing-root'))->tags()->find('missing'));
    $loop = ['items' => [], 'links' => ['next' => "$url/api/v1/budgets/studio/loop?page=1"]];
    fails(TransportException::class, function () use ($client, $loop) {
        foreach ($client->pages($loop) as $i => $page) {
            check($i < 12);
        }
    });
    check($tags->find('missing') === null);
    $item = $tags->get('t1');
    check($tags->update($item, ['hidden' => true], Client::requestId())['action'] === 'edit');
    check($tags->delete($item, Client::requestId())['action'] === 'delete');
    check($client->openApi()['openapi'] === '3.1.1');
    fails(InvalidArgumentException::class, fn() => $client->accounts()->delete($item, Client::requestId()));
    $item['actions']['delete']['ifMatch'] .= "\r\nX: header";
    fails(InvalidArgumentException::class, fn() => $tags->delete($item, Client::requestId()));
    echo "OK discovery, authentication, paging, errors, writes, catalog versions and icons\n";
} finally {
    proc_terminate($server);
    fclose($pipes[2]);
    proc_close($server);
}

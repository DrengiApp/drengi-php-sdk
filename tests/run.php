<?php
declare(strict_types=1);

use Drengi\Sdk\ApiException;
use Drengi\Sdk\Client;
use Drengi\Sdk\TransactionQuery;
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
    $error = fails(ApiException::class, fn() => $tx->list(new TransactionQuery(text: 'conflict')));
    check($error->status === 409 && $error->errorCode === 'snapshot_changed');
    $error = fails(TransportException::class, fn() => $tx->list());
    check($error->getMessage() === 'Untrusted API link.');

    $bot = new Client($url, 'bot');
    $id = Client::requestId();
    check((bool) preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $id));
    $write = $bot->transactions();
    $receipt = $write->createExpense('cash', 'food', '90071992.54740993', 'btc', $end, $id, 'Обед');
    $line = $receipt['sent']['lines'][0];
    check($receipt['requestId'] === $id && $line['amount'] === '-90071992.54740993');
    check($line['occurredAt'] === '2026-03-30T01:00:00+02:00' && $line['categoryId'] === 'food');
    check($bot->requestStatus($id)['transactionId'] === $receipt['transactionId']);
    $transfer = $write->createTransfer('cash', 'card', '1.50', 'eur', $start, Client::requestId());
    check(array_column($transfer['sent']['lines'], 'amount') === ['-1.50', '1.50']);
    fails(InvalidArgumentException::class, fn() => $bot->requestStatus('bad'));
    fails(InvalidArgumentException::class, fn() => $write->create([], "bad\r\nX: header"));
    fails(InvalidArgumentException::class, fn() => $write->createIncome('a', 's', '0.00', 'eur', $start, $id));

    $tags = $client->tags();
    check($tags->find('missing') === null);
    $item = $tags->get('t1');
    check($tags->update($item, ['hidden' => true], Client::requestId())['action'] === 'edit');
    check($tags->delete($item, Client::requestId())['action'] === 'delete');
    fails(InvalidArgumentException::class, fn() => $client->accounts()->delete($item, Client::requestId()));
    $item['actions']['delete']['ifMatch'] .= "\r\nX: header";
    fails(InvalidArgumentException::class, fn() => $tags->delete($item, Client::requestId()));
    echo "OK discovery, authentication, paging, errors, writes and catalog versions\n";
} finally {
    proc_terminate($server);
    fclose($pipes[2]);
    proc_close($server);
}

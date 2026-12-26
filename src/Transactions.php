<?php
declare(strict_types=1);

namespace Drengi\Sdk;

final readonly class Transactions
{
    /** @internal */
    public function __construct(private Api $api) {}

    public function page(TransactionQuery $query = new TransactionQuery()): array
    {
        return $this->api->collection($this->api->link('transactions'), $query->parameters());
    }

    /** @return \Generator<int, array{id:string, type:string, version:string, lines:list<array>, ...}> */
    public function iterate(TransactionQuery $query = new TransactionQuery()): \Generator
    {
        foreach ($this->api->pages($this->page($query)) as $page) {
            foreach ($page['items'] as $item) {
                if (!Api::isId($item['id'] ?? null) || !is_string($item['type'] ?? null)
                    || !is_string($item['version'] ?? null)
                    || !is_array($item['lines'] ?? null) || !array_is_list($item['lines'])) {
                    throw new TransportException('Invalid transaction.');
                }
                yield $item;
            }
        }
    }

    /** @return list<array{id:string, type:string, version:string, lines:list<array>, ...}> */
    public function list(TransactionQuery $query = new TransactionQuery()): array
    {
        return iterator_to_array($this->iterate($query), false);
    }

    /** @return \Generator<int, array{transactionId:string, transactionType:string, matched:true, ...}> */
    public function matchedLines(TransactionQuery $query = new TransactionQuery()): \Generator
    {
        foreach ($this->iterate($query) as $transaction) {
            foreach ($transaction['lines'] as $line) {
                if (!is_bool($line['matched'] ?? null)) {
                    throw new TransportException('Missing match flag on a transaction line.');
                }
                if ($line['matched']) {
                    yield ['transactionId' => $transaction['id'], 'transactionType' => $transaction['type']] + $line;
                }
            }
        }
    }

    public function get(string $id, bool $timeDetails = false): array
    {
        return $this->api->item($this->api->link('transactions', $id), $id, $timeDetails ? ['timeDetails' => 'true'] : []);
    }

    /**
     * @param array{rules?:list<array>, undoVersion?:string, timezone?:string, previewToken?:string, offset?:int, limit?:int, status?:string} $fields
     * @return array{previewToken:string, items:list<array>, nextOffset:?int, counts:array, crossings:array, total:int, timezone:string}
     */
    public function previewTimeChange(array $fields): array
    {
        return $this->api->previewTimeChange($fields);
    }

    /**
     * @param array{previewToken:string, rules?:list<array>, undoVersion?:string, timezone?:string, excludeIds?:list<string>, excludeBlocked?:bool, reason?:string} $fields
     * @return array{action:'timeChange', operations:int, requestId:string, version:string, ...}
     */
    public function applyTimeChange(array $fields, string $requestId): array
    {
        return $this->api->applyTimeChange($fields, $requestId);
    }

    /** Use fullwidth brackets so text from an external source cannot mention or create tags. */
    public static function plainNote(string $note): string
    {
        return strtr($note, ['[' => '［', ']' => '］']);
    }

    /** @param list<array> $lines Signed amounts or minor units, as in the v1 contract. */
    public function create(array $lines, string $requestId, string $reason = '', ?string $timezone = null): array
    {
        $body = self::body($lines, $reason, $timezone);
        return $this->api->write($this->api->routes(), 'createTransaction', 'transactions', $requestId, $body);
    }

    public function createExpense(
        string $accountId,
        ?string $categoryId,
        string $amount,
        string $assetId,
        \DateTimeInterface $occurredAt,
        string $requestId,
        string $note = '',
        array $tagIds = [],
    ): array {
        $line = self::line('expense', $accountId, $amount, $assetId, $occurredAt, $note, $tagIds, true);
        if ($categoryId !== null) {
            $line['categoryId'] = $categoryId;
        }
        return $this->create([$line], $requestId, timezone: self::zone($occurredAt));
    }

    public function createIncome(
        string $accountId,
        ?string $sourceId,
        string $amount,
        string $assetId,
        \DateTimeInterface $occurredAt,
        string $requestId,
        string $note = '',
        array $tagIds = [],
    ): array {
        $line = self::line('income', $accountId, $amount, $assetId, $occurredAt, $note, $tagIds, false);
        if ($sourceId !== null) {
            $line['sourceId'] = $sourceId;
        }
        return $this->create([$line], $requestId, timezone: self::zone($occurredAt));
    }

    public function createTransfer(
        string $fromAccountId,
        string $toAccountId,
        string $amount,
        string $assetId,
        \DateTimeInterface $occurredAt,
        string $requestId,
        string $note = '',
        array $tagIds = [],
    ): array {
        return $this->create([
            self::line('transfer', $fromAccountId, $amount, $assetId, $occurredAt, $note, $tagIds, true),
            self::line('transfer', $toAccountId, $amount, $assetId, $occurredAt, $note, $tagIds, false),
        ], $requestId, timezone: self::zone($occurredAt));
    }

    public function createExchange(
        string $accountId,
        string $soldAmount,
        string $soldAssetId,
        string $boughtAmount,
        string $boughtAssetId,
        \DateTimeInterface $occurredAt,
        string $requestId,
        string $note = '',
        array $tagIds = [],
    ): array {
        return $this->create([
            self::line('exchange', $accountId, $soldAmount, $soldAssetId, $occurredAt, $note, $tagIds, true),
            self::line('exchange', $accountId, $boughtAmount, $boughtAssetId, $occurredAt, $note, $tagIds, false),
        ], $requestId, timezone: self::zone($occurredAt));
    }

    private static function zone(\DateTimeInterface $date): ?string
    {
        $zone = $date->getTimezone()->getName();
        if ($zone === $date->format('P')) return null;
        return in_array($zone, ['Z', 'GMT', 'Etc/UTC', 'Etc/GMT'], true) ? 'UTC' : $zone;
    }

    private static function body(array $lines, string $reason, ?string $timezone): array
    {
        if (!array_is_list($lines) || !$lines || count($lines) > 150) {
            throw new \InvalidArgumentException('Pass a list of 1 to 150 lines. Use array_values() after filtering.');
        }
        foreach ($lines as $line) {
            if (!is_array($line) || array_is_list($line)) {
                throw new \InvalidArgumentException('Each line must be an associative array.');
            }
            if (array_key_exists('tagIds', $line) && (!is_array($line['tagIds']) || !array_is_list($line['tagIds']))) {
                throw new \InvalidArgumentException('Pass tagIds as a list. Use array_values() after filtering.');
            }
        }
        if ($timezone === null) return compact('lines', 'reason');
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new \InvalidArgumentException('Use a named timezone such as Europe/Podgorica or UTC.');
        }
        return compact('lines', 'reason', 'timezone');
    }

    private static function line(
        string $type, string $accountId, string $amount, string $assetId, \DateTimeInterface $when,
        string $note, array $tagIds, bool $debit,
    ): array {
        if (!preg_match('/^(?:0|[1-9][0-9]{0,18})(?:\.[0-9]{1,18})?$/D', $amount) || !preg_match('/[1-9]/', $amount)) {
            throw new \InvalidArgumentException('Expected a positive decimal amount.');
        }
        $occurredAt = $when->format(DATE_ATOM);
        $amount = $debit ? '-' . $amount : $amount;
        return compact('type', 'accountId', 'amount', 'assetId', 'occurredAt', 'note', 'tagIds');
    }

    /** @param list<array> $lines Partial line patches, additions or removals. */
    public function update(array $transaction, array $lines, string $requestId, string $reason = '', ?string $timezone = null): array
    {
        $expectedVersion = $transaction['version'];
        $path = 'transactions/' . Api::id($transaction['id']);
        $body = compact('expectedVersion') + self::body($lines, $reason, $timezone);
        return $this->api->write($transaction, 'update', $path, $requestId, $body);
    }

    public function void(array $transaction, string $reason, string $requestId): array
    {
        $expectedVersion = $transaction['version'];
        $path = 'transactions/' . Api::id($transaction['id']) . '/void';
        return $this->api->write($transaction, 'void', $path, $requestId, compact('expectedVersion', 'reason'));
    }
}

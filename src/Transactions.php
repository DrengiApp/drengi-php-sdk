<?php
declare(strict_types=1);

namespace Drengi\Sdk;

final readonly class Transactions
{
    /** @internal */
    public function __construct(private Api $api) {}

    public function page(TransactionQuery $query = new TransactionQuery()): array
    {
        return $this->api->get($this->api->link('transactions'), (array) $query);
    }

    /** @return \Generator<int, array{id:string, type:string, version:string, lines:list<array>, ...}> */
    public function iterate(TransactionQuery $query = new TransactionQuery()): \Generator
    {
        foreach ($this->api->pages($this->page($query)) as $page) {
            foreach ($page['items'] as $item) {
                yield $item;
            }
        }
    }

    /** @return list<array{id:string, type:string, version:string, lines:list<array>, ...}> */
    public function list(TransactionQuery $query = new TransactionQuery()): array
    {
        return iterator_to_array($this->iterate($query), false);
    }

    public function get(string $id): array
    {
        return $this->api->get($this->api->link('transactions', $id));
    }

    /** @param list<array> $lines Signed amounts or minor units, as in the v1 contract. */
    public function create(array $lines, string $requestId, string $reason = '', ?string $timezone = null): array
    {
        $body = self::body($lines, $reason, $timezone);
        return $this->api->write($this->api->routes(), 'createTransaction', 'transactions', $requestId, $body);
    }

    public function createExpense(
        string $accountId,
        string $categoryId,
        string $amount,
        string $assetId,
        \DateTimeInterface $occurredAt,
        string $requestId,
        string $note = '',
        array $tagIds = [],
    ): array {
        $line = self::line('expense', $accountId, $amount, $assetId, $occurredAt, $note, $tagIds, true);
        return $this->create([$line + compact('categoryId')], $requestId, timezone: self::zone($occurredAt));
    }

    public function createIncome(
        string $accountId,
        string $sourceId,
        string $amount,
        string $assetId,
        \DateTimeInterface $occurredAt,
        string $requestId,
        string $note = '',
        array $tagIds = [],
    ): array {
        $line = self::line('income', $accountId, $amount, $assetId, $occurredAt, $note, $tagIds, false);
        return $this->create([$line + compact('sourceId')], $requestId, timezone: self::zone($occurredAt));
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

    private static function zone(\DateTimeInterface $date): string
    {
        $zone = $date->getTimezone()->getName();
        return $zone === 'Z' ? 'UTC' : $zone;
    }

    private static function body(array $lines, string $reason, ?string $timezone): array
    {
        if ($timezone !== null) {
            if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
                throw new \InvalidArgumentException('Use a named timezone such as Europe/Podgorica or UTC.');
            }
            return compact('lines', 'reason', 'timezone');
        }
        foreach ($lines as $line) {
            if (preg_match('/[+-]\d{2}:\d{2}$/D', $line['occurredAt'] ?? '')) {
                throw new \InvalidArgumentException('A numeric offset requires a named timezone. Use Z for UTC.');
            }
        }
        return compact('lines', 'reason');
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

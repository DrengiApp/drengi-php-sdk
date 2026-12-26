<?php
declare(strict_types=1);

namespace Drengi\Sdk;

final readonly class TransactionQuery
{
    public function __construct(
        public ?string $from = null,
        public ?string $to = null,
        public ?string $account = null,
        public ?string $asset = null,
        public ?string $type = null,
        public ?string $category = null,
        public ?string $source = null,
        public ?string $tag = null,
        public ?string $author = null,
        public ?string $text = null,
        public ?string $timezone = null,
        public int $limit = 50,
        public ?string $timeBasis = null,
        public ?string $fromAt = null,
        public ?string $beforeAt = null,
        public ?string $recordedZone = null,
        public ?string $recordedOffset = null,
        public bool $timeDetails = false,
    ) {
        if ($timeBasis !== null || $fromAt !== null || $beforeAt !== null) {
            if (!in_array($timeBasis, ['instant', 'wall'], true) || $fromAt === null || $beforeAt === null
                || $from !== null || $to !== null || $type === 'opening') {
                throw new \InvalidArgumentException('Use timeBasis, fromAt and beforeAt together instead of calendar dates.');
            }
        }
    }

    /** @internal */
    public function parameters(): array
    {
        return ['timeDetails' => $this->timeDetails ? 'true' : null] + (array) $this;
    }

    /** From inclusive, before exclusive. Wall time uses the clock shown by each argument. */
    public static function forInterval(
        \DateTimeInterface $from,
        \DateTimeInterface $before,
        ?string $account = null,
        ?string $asset = null,
        string $timeBasis = 'instant',
        bool $timeDetails = false,
        ?string $recordedZone = null,
        ?string $recordedOffset = null,
        int $limit = 50,
    ): self {
        $wall = $timeBasis === 'wall';
        $format = $wall ? 'Y-m-d\TH:i:s' : DATE_ATOM;
        $fromAt = $from->format($format);
        $beforeAt = $before->format($format);
        if ($wall ? $fromAt >= $beforeAt : $from->getTimestamp() >= $before->getTimestamp()) {
            throw new \InvalidArgumentException('The interval must span at least one second.');
        }
        return new self(
            account: $account, asset: $asset, limit: $limit,
            timeBasis: $timeBasis, fromAt: $fromAt, beforeAt: $beforeAt,
            recordedZone: $recordedZone, recordedOffset: $recordedOffset, timeDetails: $timeDetails,
        );
    }

    /** Both calendar dates are inclusive, in the timezone of the first date. */
    public static function forDateRange(
        \DateTimeInterface $from,
        \DateTimeInterface $to,
        ?string $account = null,
        ?string $asset = null,
    ): self {
        if ($from > $to) {
            throw new \InvalidArgumentException('Reversed date range.');
        }
        $zone = $from->getTimezone();
        $timezone = match ($zone->getName()) {
            'Z', '+00:00', '-00:00', 'GMT', 'Etc/UTC', 'Etc/GMT' => 'UTC',
            default => $zone->getName(),
        };
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new \InvalidArgumentException('Use a named timezone for a calendar range.');
        }
        return new self(
            from: $from->format('Y-m-d'),
            to: \DateTimeImmutable::createFromInterface($to)->setTimezone($zone)->format('Y-m-d'),
            account: $account,
            asset: $asset,
            timezone: $timezone,
        );
    }
}

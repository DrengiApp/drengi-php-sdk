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
    ) {}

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
            'Z', '+00:00', '-00:00', 'GMT' => 'UTC',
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

<?php
declare(strict_types=1);

namespace Drengi\Sdk;

final readonly class Client
{
    private Api $api;

    public function __construct(string $domain, #[\SensitiveParameter] string $apiKey, int $timeout = 30)
    {
        $this->api = new Api($domain, $apiKey, $timeout);
    }

    /** Generate once and persist before sending a new write. */
    public static function requestId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public function root(): array
    {
        return $this->api->root();
    }

    public function budget(): array
    {
        return $this->api->budget();
    }

    public function budgets(): array
    {
        $url = $this->root()['links']['budgets'] ?? null;
        if (!is_string($url)) {
            throw new TransportException('Missing budgets link.');
        }
        return $this->api->collection($url)['items'];
    }

    public function openApi(): array
    {
        return $this->api->openApi();
    }

    /**
     * @return array{requestId:string, version:string, action:'create'|'edit'|'void', transactionId:string, ...}
     *     |array{requestId:string, version:string, action:'create'|'edit'|'delete'|'merge', resource:string, resourceId:string, targetId?:string, ...}
     *     |array{requestId:string, version:string, action:'timeChange', operations:int, ...}
     */
    public function requestStatus(string $requestId): array
    {
        return $this->api->requestStatus($requestId);
    }

    /** @param 'url'|'data'|null $icon Embed icon instead of iconId in list(), get() and find(). */
    public function accounts(?string $icon = null): Catalog
    {
        if ($icon !== null) {
            self::checkIconFormat($icon);
        }
        return new Catalog($this->api, 'accounts', 'createAccount', compact('icon'));
    }

    /**
     * @param list<string>|null $ids Omit for the entire gallery, or pass 1–100 IDs.
     * @param 'url'|'data' $format
     * @return list<array{id:string, createdAt:?string, url:string, links:array{self:string}, version?:string, actions?:array, ...}>
     */
    public function icons(?array $ids = null, string $format = 'url'): array
    {
        self::checkIconFormat($format);
        if ($ids !== null) {
            if ($ids === [] || count($ids) > 100) {
                throw new \InvalidArgumentException('Pass 1 to 100 icon IDs.');
            }
            foreach ($ids as $id) {
                Api::id($id);
            }
        }
        return $this->api->collection($this->api->link('icons'), [
            'ids' => $ids === null ? null : implode(',', $ids),
            'format' => $format,
        ])['items'];
    }

    /**
     * @param 'url'|'data' $format
     * @return array{id:string, createdAt:?string, url:string, links:array{self:string}, version?:string, actions?:array, ...}
     */
    public function icon(string $id, string $format = 'url'): array
    {
        self::checkIconFormat($format);
        return $this->api->item($this->api->link('icons', $id), $id, compact('format'));
    }

    private function iconCatalog(): Catalog
    {
        return new Catalog($this->api, 'icons', 'createIcon');
    }

    /** @param array{url:string, reason?:string} $fields Inline PNG, JPEG or WebP data URL. */
    public function createIcon(array $fields, string $requestId): array
    {
        return $this->iconCatalog()->create($fields, $requestId);
    }

    /** @param array{url?:string, resetUrl?:true, reason?:string} $fields Replace the image, rotate the public URL or both. */
    public function updateIcon(array $icon, array $fields, string $requestId): array
    {
        if (!isset($icon['version'])) {
            throw new \LogicException('Read a versioned icon before updating it.');
        }
        return $this->iconCatalog()->update($icon, $fields, $requestId);
    }

    public function deleteIcon(array $icon, string $requestId): array
    {
        return $this->iconCatalog()->delete($icon, $requestId);
    }

    private static function checkIconFormat(string $format): void
    {
        if (!in_array($format, ['url', 'data'], true)) {
            throw new \InvalidArgumentException('Use url or data for icons.');
        }
    }

    public function categories(): Catalog
    {
        return new Catalog($this->api, 'categories', 'createCategory');
    }

    public function sources(): Catalog
    {
        return new Catalog($this->api, 'sources', 'createSource');
    }

    public function tags(): Catalog
    {
        return new Catalog($this->api, 'tags', 'createTag');
    }

    public function assets(): Catalog
    {
        return new Catalog($this->api, 'assets', 'createAsset');
    }

    public function instruments(): array
    {
        return $this->api->collection($this->api->link('instruments'))['items'];
    }

    public function authors(): array
    {
        return $this->api->collection($this->api->link('authors'))['items'];
    }

    /** @return array{items: list<array{accountId:string, assetId:string, amount:string, minor:string}>, valuation?:array, ...} */
    public function balances(
        ?string $date = null,
        ?string $account = null,
        ?string $target = null,
        ?string $timezone = null,
        ?string $through = null,
    ): array {
        return $this->api->collection($this->api->link('balances'), compact('date', 'account', 'target', 'timezone', 'through'));
    }

    public function rates(?string $date = null, ?string $timezone = null): array
    {
        return $this->api->collection($this->api->link('rates'), compact('date', 'timezone'));
    }

    public function summary(
        ?string $from = null,
        ?string $to = null,
        ?string $account = null,
        ?string $asset = null,
        ?string $tag = null,
        ?string $author = null,
        ?string $timezone = null,
    ): array {
        return $this->api->collection($this->api->link('summary'), compact('from', 'to', 'account', 'asset', 'tag', 'author', 'timezone'));
    }

    public function transactions(): Transactions
    {
        return new Transactions($this->api);
    }

    public function statement(
        string $account,
        ?string $from = null,
        ?string $to = null,
        ?string $asset = null,
        ?string $timezone = null,
        int $limit = 50,
    ): array {
        return $this->api->collection($this->api->link('accounts', $account) . '/statement', compact('from', 'to', 'asset', 'timezone', 'limit'));
    }

    public function changes(string $after = '0', int $limit = 50): array
    {
        return $this->api->collection($this->api->link('changes'), compact('after', 'limit'));
    }

    /** @return \Generator<int, array> Includes the first page. Stops before links.poll. */
    public function pages(array $first): \Generator
    {
        return $this->api->pages($first);
    }
}

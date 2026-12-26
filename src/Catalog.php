<?php
declare(strict_types=1);

namespace Drengi\Sdk;

final readonly class Catalog
{
    /** @internal */
    public function __construct(
        private Api $api,
        private string $collection,
        private string $createAction,
        private array $query = [],
    ) {}

    /** @return list<array{id:string, name:string, version:string, ...}> */
    public function list(): array
    {
        $items = $this->api->collection($this->api->link($this->collection), $this->query)['items'];
        foreach ($items as $item) {
            if (!Api::isId($item['id'] ?? null)) {
                throw new TransportException('Missing or invalid catalog ID.');
            }
        }
        return $items;
    }

    /** @return array<string|int, array{id:string, name:string, version:string, ...}> */
    public function indexed(): array
    {
        $byId = [];
        foreach ($this->list() as $item) {
            $id = $item['id'];
            if (isset($byId[$id])) {
                throw new TransportException('Duplicate catalog ID.');
            }
            $byId[$id] = $item;
        }
        return $byId;
    }

    public function get(string $id): array
    {
        return $this->api->item($this->api->link($this->collection, $id), $id, $this->query);
    }

    public function find(string $id): ?array
    {
        $url = $this->api->link($this->collection, $id);
        try {
            return $this->api->item($url, $id, $this->query);
        } catch (ApiException $error) {
            if ($error->status !== 404 || $error->errorCode !== 'not_found') {
                throw $error;
            }
            return null;
        }
    }

    public function create(array $fields, string $requestId): array
    {
        return $this->api->write($this->api->routes(), $this->createAction, $this->collection, $requestId, $fields);
    }

    public function update(array $item, array $fields, string $requestId): array
    {
        $path = $this->collection . '/' . Api::id($item['id']);
        return $this->api->write($item, 'update', $path, $requestId, ['expectedVersion' => $item['version']] + $fields);
    }

    public function delete(array $item, string $requestId): array
    {
        return $this->api->write($item, 'delete', $this->collection . '/' . Api::id($item['id']), $requestId, null);
    }

    public function previewMerge(string $sourceId, string $targetId): array
    {
        return $this->api->get($this->api->link($this->collection, $sourceId) . '/merge', compact('targetId'));
    }

    public function merge(array $preview, string $requestId, string $reason = ''): array
    {
        $path = $this->collection . '/' . Api::id($preview['source']['id']) . '/merge';
        return $this->api->write($preview, 'merge', $path, $requestId, [
            'targetId' => $preview['target']['id'],
            'previewToken' => $preview['previewToken'],
            'reason' => $reason,
        ]);
    }
}

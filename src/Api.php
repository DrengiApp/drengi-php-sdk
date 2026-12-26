<?php
declare(strict_types=1);

namespace Drengi\Sdk;

/** @internal Shared by the services of one client. */
final class Api
{
    private readonly string $root;
    private readonly \SensitiveParameterValue $token;
    private ?\CurlHandle $curl = null;
    private ?string $budgetUrl = null;
    private ?array $routes = null;

    public function __construct(string $domain, #[\SensitiveParameter] string $apiKey, private readonly int $timeout)
    {
        $origin = strtolower(rtrim($domain, '/'));
        if (!str_contains($origin, '://')) {
            $origin = 'https://' . $origin;
        }
        if (!preg_match('~^https?://[a-z0-9.-]+(?::[0-9]+)?$~D', $origin)
            || !filter_var($origin, FILTER_VALIDATE_URL)
            || (str_starts_with($origin, 'http:') && parse_url($origin, PHP_URL_HOST) !== '127.0.0.1')) {
            throw new \InvalidArgumentException('Use an HTTPS domain or http://127.0.0.1 with the local port.');
        }
        if (!preg_match('/^[a-zA-Z0-9._~-]+$/D', $apiKey) || $timeout < 1) {
            throw new \InvalidArgumentException('Invalid API key or timeout.');
        }
        $this->root = $origin . '/api/v1';
        $this->token = new \SensitiveParameterValue($apiKey);
    }

    public function openApi(): array
    {
        return $this->get($this->root . '/openapi.json');
    }

    private function isBudgetLink(mixed $url, string $suffix = ''): bool
    {
        // Old and current budget IDs are both valid, even for replay after a rename.
        $pattern = preg_quote($this->root, '~') . '/budgets/[a-zA-Z0-9_-]{1,128}' . preg_quote($suffix, '~');
        return is_string($url) && preg_match('~^' . $pattern . '$~D', $url) === 1;
    }

    public function root(): array
    {
        $root = $this->get($this->root);
        $url = $root['links']['budget'] ?? null;
        if (($root['version'] ?? null) !== 'v1' || !$this->isBudgetLink($url)) {
            throw new TransportException('Missing or invalid v1 budget link.');
        }
        $this->budgetUrl = $url;
        $this->routes = null;
        return $root;
    }

    private function budgetUrl(): string
    {
        if ($this->budgetUrl === null) {
            $this->root();
        }
        return $this->budgetUrl;
    }

    public function budget(): array
    {
        $budget = $this->get($this->budgetUrl());
        if (!$this->isBudgetLink($budget['links']['self'] ?? null)) {
            throw new TransportException('Invalid budget response.');
        }
        $this->budgetUrl = $budget['links']['self'];
        $this->routes = ['links' => $budget['links'], 'actions' => $budget['actions'] ?? []];
        return $budget;
    }

    public function routes(): array
    {
        if ($this->routes === null) {
            $this->budget();
        }
        return $this->routes;
    }

    public function link(string $name, ?string $id = null): string
    {
        $url = $this->routes()['links'][$name] ?? throw new ApiException(403, 'insufficient_scope', 'Missing budget link: ' . $name);
        if (!$this->isBudgetLink($url, '/' . $name)) {
            throw new TransportException('Invalid collection link.');
        }
        return $id === null ? $url : $url . '/' . self::id($id);
    }

    public static function id(string $id): string
    {
        if (!self::isId($id)) {
            throw new \InvalidArgumentException('Invalid resource ID.');
        }
        return $id;
    }

    public static function isId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[a-zA-Z0-9_-]{1,160}$/D', $id) === 1;
    }

    public function get(string $url, array $query = []): array
    {
        $params = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        return $this->request('GET', $url . ($params === '' ? '' : '?' . $params));
    }

    public function item(string $url, string $id, array $query = []): array
    {
        $item = $this->get($url, $query);
        if (($item['id'] ?? null) !== $id) {
            throw new TransportException('Missing or unexpected resource ID.');
        }
        return $item;
    }

    public function collection(string $url, array $query = []): array
    {
        $data = $this->get($url, $query);
        self::checkItems($data);
        return $data;
    }

    private static function checkItems(array $data): void
    {
        if (!is_array($data['items'] ?? null) || !array_is_list($data['items'])) {
            throw new TransportException('Expected an items list.');
        }
        foreach ($data['items'] as $item) {
            if (!is_array($item) || array_is_list($item)) {
                throw new TransportException('Expected an object in items.');
            }
        }
    }

    /** @return \Generator<int, array> */
    public function pages(array $page): \Generator
    {
        // Brent's cycle detection keeps one checkpoint even for very long exports.
        $current = $checkpoint = $page['links']['self'] ?? null;
        $remaining = $window = 2;
        while (true) {
            self::checkItems($page);
            if (!is_array($page['links'] ?? null) || !array_key_exists('next', $page['links'])) {
                throw new TransportException('Invalid page.');
            }
            yield $page;
            $next = $page['links']['next'];
            if ($next === null) {
                return;
            }
            if (!is_string($next) || $next === ($page['links']['self'] ?? null) || $next === $current || $next === $checkpoint) {
                throw new TransportException('Invalid next link.');
            }
            if (--$remaining === 0) {
                $checkpoint = $next;
                $window *= 2;
                $remaining = $window;
            }
            $current = $next;
            $page = $this->get($next);
        }
    }

    private static function uuid(string $id): string
    {
        if (!preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', $id)) {
            throw new \InvalidArgumentException('Use a UUID as the request ID.');
        }
        return strtolower($id);
    }

    private static function receipt(array $result, string $requestId, ?string $expected = null, ?string $path = null): array
    {
        $action = $result['action'] ?? null;
        $id = $result['transactionId'] ?? $result['resourceId'] ?? null;
        if ($action === 'timeChange') {
            $resource = 'time-changes';
            $valid = is_int($result['operations'] ?? null) && $result['operations'] >= 0 && $id === null;
        } elseif (isset($result['transactionId'])) {
            $resource = 'transactions';
            $valid = in_array($action, ['create', 'edit', 'void'], true) && !isset($result['resourceId']);
        } else {
            $resource = $result['resource'] ?? null;
            $valid = in_array($resource, ['accounts', 'assets', 'categories', 'sources', 'tags', 'icons'], true)
                && in_array($action, ['create', 'edit', 'delete', 'merge'], true)
                && ($action !== 'merge' || self::isId($result['targetId'] ?? null));
        }
        if (!$valid || ($result['requestId'] ?? null) !== $requestId
            || !is_string($result['version'] ?? null) || !preg_match('/^(0|[1-9][0-9]*)$/D', $result['version'])
            || ($action !== 'timeChange' && !self::isId($id))
            || ($expected !== null && $action !== $expected)) {
            throw new TransportException('Invalid write confirmation.');
        }
        if ($path !== null) {
            $parts = explode('/', $path);
            if ($resource !== $parts[0] || (isset($parts[1]) && $parts[1] !== $id)) {
                throw new TransportException('Write confirmation for another resource.');
            }
        }
        return $result;
    }

    public function requestStatus(string $requestId): array
    {
        $id = self::uuid($requestId);
        return self::receipt($this->get($this->budgetUrl() . '/requests/' . $id), $id);
    }

    public function previewTimeChange(array $fields): array
    {
        $preview = $this->request('POST', $this->budgetUrl() . '/time-changes/preview', [], $fields);
        self::checkItems($preview);
        if (!is_string($preview['previewToken'] ?? null) || trim($preview['previewToken']) === ''
            || !array_key_exists('nextOffset', $preview)
            || ($preview['nextOffset'] !== null && (!is_int($preview['nextOffset']) || $preview['nextOffset'] <= ($fields['offset'] ?? 0)))) {
            throw new TransportException('Invalid time change preview.');
        }
        return $preview;
    }

    public function applyTimeChange(array $fields, string $requestId): array
    {
        if (!is_string($fields['previewToken'] ?? null) || trim($fields['previewToken']) === '') {
            throw new \InvalidArgumentException('Pass the previewToken from previewTimeChange().');
        }
        $id = self::uuid($requestId);
        $result = $this->request('POST', $this->budgetUrl() . '/time-changes', ['Idempotency-Key: ' . $id], $fields);
        return self::receipt($result, $id, 'timeChange', 'time-changes');
    }

    public function write(array $document, string $action, string $path, string $requestId, ?array $body): array
    {
        $route = $document['actions'][$action] ?? throw new \LogicException('Action unavailable: ' . $action);
        $method = match ($action) {
            'delete' => 'DELETE',
            'update' => 'PATCH',
            default => 'POST',
        };
        $url = $route['href'] ?? '';
        if (($route['method'] ?? null) !== $method || !$this->isBudgetLink($url, '/' . $path)) {
            throw new \InvalidArgumentException('Action does not match the requested resource.');
        }
        $requestId = self::uuid($requestId);
        $headers = ['Idempotency-Key: ' . $requestId];
        if ($method === 'DELETE') {
            $etag = $route['ifMatch'] ?? '';
            if (!preg_match('/^"[a-f0-9]{64}"$/D', $etag)) {
                throw new \InvalidArgumentException('Missing or invalid If-Match value.');
            }
            $headers[] = 'If-Match: ' . $etag;
        }
        $expected = match ($action) {
            'update' => 'edit',
            'delete', 'merge', 'void' => $action,
            default => 'create',
        };
        $result = self::receipt($this->request($method, $url, $headers, $body), $requestId, $expected, $path);
        if ($action === 'merge' && $result['targetId'] !== $body['targetId']) {
            throw new TransportException('Write confirmation for another merge target.');
        }
        return $result;
    }

    private function request(string $method, string $url, array $headers = [], ?array $body = null): array
    {
        if (($url !== $this->root && !str_starts_with($url, $this->root . '/'))
            || preg_match('~[\x00-\x20#\\\\]|\.\./~', $url)) {
            throw new TransportException('Untrusted API link.');
        }
        // Keep the connection pool, never the previous method, body or headers.
        $curl = $this->curl ??= curl_init();
        curl_reset($curl);
        curl_setopt($curl, CURLOPT_URL, $url);
        if (str_starts_with($url, 'http://127.0.0.1')) {
            curl_setopt($curl, CURLOPT_NOPROXY, '*');
        }
        $headers[] = 'Accept: application/json';
        if ($url !== $this->root . '/openapi.json') {
            $headers[] = 'Authorization: Bearer ' . $this->token->getValue();
        }
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode((object) $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_TIMEOUT => $this->timeout,
        ]);
        $raw = curl_exec($curl);
        if ($raw === false) {
            throw new TransportException('Drengi connection failed.', curl_errno($curl));
        }
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $data = json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);
        if ($status >= 400 && is_string($data['error']['code'] ?? null) && is_string($data['error']['message'] ?? null)) {
            $error = $data['error'];
            throw new ApiException($status, $error['code'], $error['message'], array_diff_key($error, ['code' => 1, 'message' => 1]));
        }
        if (!in_array($status, [200, 201], true) || !is_array($data) || array_is_list($data)) {
            throw new TransportException('Unexpected Drengi response.', $status);
        }
        return $data;
    }
}

# Drengi PHP SDK

PHP-клиент для [API v1 Дреньги](https://github.com/DrengiApp/drengi/blob/master/docs/14-api.md).
Нужны PHP 8.2 или новее в ветке 8.x и расширение cURL. Один ключ открывает один бюджет.

```php
use Drengi\Sdk\Client;

require 'vendor/autoload.php';

$client = new Client('drengi.example.com', getenv('DRENGI_TOKEN') ?: throw new RuntimeException('Нужен ключ'));
$budget = $client->budget();
echo $budget['name'], PHP_EOL;
```

## Установка

В каталоге своего приложения выполни команду Composer.

```sh
composer require 'drengi/php-sdk:^0.3'
```

[История изменений](CHANGELOG.md) · [Релизы на GitHub](https://github.com/DrengiApp/drengi-php-sdk/releases)

Возможности SDK 0.3.0 проверены с Drengi 0.9.7. При обновлении с 0.2.x
поменяй ограничение версии в Composer. До обновления проверь
[статус незавершённых записей](#ошибки-и-повторная-отправка).

В нужном бюджете открой «Настройки → API-ключи». Для проверки подключения
хватит `identity`, для справочников нужен `catalog`, для остатков — `balances`,
для журнала и выписок — `ledger`. Права на запись выдаются отдельно.
Храни ключ вне кода и передавай его через окружение.

Можно указать домен или полный адрес вида `https://drengi.example.com` без пути.
Для локальной установки поддерживается `http://127.0.0.1` с портом.
Третий аргумент `timeout` ограничивает каждый запрос в секундах, по умолчанию 30.
Клиент не следует перенаправлениям и принимает ссылки только на API той же установки.

## Чтение

```php
use Drengi\Sdk\TransactionQuery;

$accounts = $client->accounts()->list();
$assets = $client->assets()->list();
$balances = $client->balances(date: '2026-03-31', account: 'cash');

foreach ($balances['items'] as $row) {
    echo $row['assetId'], ' ', $row['amount'], PHP_EOL;
}

$query = new TransactionQuery(
    from: '2026-03-01', to: '2026-03-31', account: 'cash', timezone: 'Europe/Berlin',
);
foreach ($client->transactions()->iterate($query) as $transaction) {
    foreach ($transaction['lines'] as $line) {
        if ($line['matched']) {
            echo $line['occurredAt'], ' ', $line['amount'], ' ', $line['assetId'], PHP_EOL;
        }
    }
}
```

Клиент возвращает ассоциативные массивы с именами полей из
[OpenAPI](https://github.com/DrengiApp/drengi/blob/master/contracts/openapi.json).
Идентификаторы, версии и суммы остаются строками. Для расчётов используй
`minor` и точность `scale` из карточки актива. Не переводи деньги во `float`.

- `root()` показывает профиль и права ключа, `budgets()` возвращает список бюджетов
  ключа, `budget()` заново читает текущий бюджет. Адрес берётся из
  `links.budget`. Метод `openApi()` загружает схему установки без передачи ключа.
- У `accounts()`, `assets()`, `categories()`, `sources()` и `tags()` есть
  `list()`, `indexed()`, `get($id)` и `find($id)`. Например, `$client->accounts()->indexed()`
  вернёт все счета и папки по ID за один запрос к справочнику. Если ID
  повторится, `indexed()` вызовет `TransportException`. Только `find()` возвращает `null` при
  отсутствии элемента. Список счетов включает папки. У самих счетов `kind`
  равен `account`. Методы `authors()` и `instruments()` сразу возвращают списки.
- `balances()`, `rates()` и `summary()` возвращают ответ целиком. Для оценки
  остатков укажи `target`. Если нет курсов, проверь `valuation.missingAssetIds`.
- `transactions()->get($id)` читает операцию. Для выборки `page()` возвращает
  первую страницу, `iterate()` читает все страницы по мере обхода, `list()`
  собирает их в один список. Без фильтров запрашивается весь журнал.
  Параметр `limit` задаёт размер страницы от 1 до 100. Начальные остатки
  запрашиваются отдельно через `new TransactionQuery(type: 'opening')`.
- `statement('cash', from: '2026-03-01', to: '2026-03-31')` возвращает
  первую страницу движений и `totals` за период. Для обхода передай ответ
  в `$client->pages($first)`. Генератор включает первую страницу.
- Для синхронизации сохрани `$client->budget()['revision']` перед начальной
  загрузкой. Читай `$client->pages($client->changes(after: $revision))`.
  Сохраняй `nextAfter` после обработки каждой страницы. Для следующего опроса
  передай последнее сохранённое значение.

### Точные интервалы и позиции

`TransactionQuery::forDateRange($from, $to)` включает оба календарных дня.
В `forInterval($from, $before)` начало входит в интервал, конец исключён.
Границы задаются с точностью до секунды. По умолчанию сравниваются моменты.

```php
$from = new DateTimeImmutable('2026-10-25T02:30:00+02:00');
$before = new DateTimeImmutable('2026-10-25T02:30:00+01:00');
$query = TransactionQuery::forInterval($from, $before, account: 'card', timeDetails: true);
foreach ($client->transactions()->matchedLines($query) as $line) {
    echo $line['transactionId'], ' ', $line['wall'], ' ', $line['minor'], PHP_EOL;
}
```

В примере выбран один час при переводе стрелок. Для отбора по местным часам
самих записей задай `timeBasis: 'wall'`. У аргументов возьмутся показания
часов без пересчёта пояса. В конструкторе `TransactionQuery` можно передать
`timeBasis`, `fromAt` и `beforeAt` вместе с другими фильтрами вместо `from` и `to`.
Для `instant` нужны строки со смещением или `Z`, для `wall` — без смещения.
`recordedZone` и `recordedOffset` принимают значения через запятую, например
`'Europe/Berlin,unnamed'` и `'+02:00'`. `timeDetails: true` доступен и в
`transactions()->get($id, timeDetails: true)`. Для датированных позиций он
добавляет `wall`, `recordedZone`, `recordedOffset` и `calculatedOffset`.

`matchedLines()` обходит страницы и возвращает только позиции с `matched: true`,
добавляя `transactionId` и `transactionType`. Для разбора обеих сторон
перевода или комиссии используй `iterate()`, он сохраняет операцию целиком.

### Описания и иконки счетов

Начиная с Drengi 0.9.6, `accounts()->list()`, `get()` и `find()` возвращают
у счетов и папок `description` и `iconId`. Без описания придёт пустая строка,
без иконки — `iconId: null`. Для чтения достаточно права `catalog:read`.

Чтобы получить все счета с картинками за один запрос, укажи `icon`.
Вместо `iconId` придёт объект `icon` или `null`.

```php
foreach ($client->accounts(icon: 'url')->list() as $account) {
    $description = $account['description'];
    $src = $account['icon']['url'] ?? null;
}

$card = $client->accounts(icon: 'data')->get('card');
$inline = $card['icon']['url'] ?? null;
```

В формате `url` поле `url` содержит публичную ссылку на PNG. По ней картинку
может открыть любой. Не отправляй по этой ссылке ключ API. В формате `data`
то же поле содержит встроенный PNG вида `data:image/png;base64,…`.

Галерею можно читать отдельно, в том числе получать свободные иконки.

```php
$card = $client->accounts()->get('card');
if ($card['iconId'] !== null) {
    $icon = $client->icon($card['iconId']);
}

$gallery = $client->icons();
foreach (array_chunk(array_column($gallery, 'id'), 100) as $ids) {
    $images = $client->icons(ids: $ids, format: 'data');
    // Обработай эту группу картинок.
}
```

В `icons(ids: …)` передай от 1 до 100 ID. Сервер пропускает повторы и неизвестные
ID. Для одной неизвестной иконки `icon()` вернёт ошибку `404`. Оба метода
принимают `format` и по умолчанию возвращают ссылки.

Начиная с Drengi 0.9.7 можно менять галерею и привязки через API.
SDK отправляет картинку в JSON как `data:` URL. Подойдут PNG, JPEG и WebP
до 5 МиБ и 16 Мп. Для каждого действия сохраняй свой UUID и параметры до отправки.

```php
$uploadId = Client::requestId();
$fields = ['url' => 'data:image/png;base64,' . base64_encode($pngBytes)];
// Сохрани $uploadId и $fields.
$created = $client->createIcon($fields, $uploadId);
$accounts = $client->accounts();
$card = $accounts->get('card');
$assignId = Client::requestId();
// Сохрани $assignId, $card и ID иконки.
$accounts->update($card, ['iconId' => $created['resourceId']], $assignId);
```

Для снятия передай `['iconId' => null]`. Перед каждой правкой перечитай карточку.
В `updateIcon($icon, $fields, $requestId)` передай новый `url`, если нужно заменить
картинку сразу во всех связанных счетах и папках. Поле `resetUrl: true` меняет
публичную ссылку, в том числе без замены картинки. Старый адрес перестанет работать.

Для `deleteIcon($icon, $requestId)` нужна свободная иконка с `actions.delete`.
SDK отправит `If-Match` из карточки. Зависимости видны в `accountIds` и `folderIds`
занятой иконки, а при ошибке `409 catalog_in_use` — в `$e->details`.

## Запись

Для каждого нового действия сгенерируй UUID и сохрани его с параметрами
до отправки. Методам `createExpense`, `createIncome`, `createTransfer`
и `createExchange` передавай положительные десятичные строки. Знак списания
и вторую позицию перевода или обмена клиент добавит сам.

```php
$tx = $client->transactions();
$requestId = Client::requestId();
$when = new DateTimeImmutable('2026-03-12 13:00:00', new DateTimeZone('Europe/Podgorica'));
// Сохрани $requestId и параметры операции в своём приложении до вызова.
$receipt = $tx->createExpense(
    accountId: 'cash', categoryId: 'food', amount: '12.30', assetId: 'eur',
    occurredAt: $when, requestId: $requestId, note: 'Обед',
);
$id = $receipt['transactionId'];
```

В `createExpense()` можно передать `categoryId: null`, а в `createIncome()` —
`sourceId: null`. SDK пропустит поле, и сервер выберет служебную статью.
В массиве для `create()` просто пропусти такой ключ.

Текст `[Поездка]` в `note` связывает позицию с тегом даже при `tagIds: []`.
Для нового тега понадобится право `catalog:create`. Если импортируешь чужой
текст, например назначение платежа, используй
`\Drengi\Sdk\Transactions::plainNote('Заказ [42]')`. Получится `Заказ ［42］`
с широкими скобками. Явные `tagIds` продолжат действовать.

Если в `DateTimeInterface` указан город, клиент передаёт его вместе со смещением
на дату операции. Если известно только смещение, достаточно, например,
`new DateTimeImmutable('2026-12-24T01:00:00+01:00')`. SDK передаст исходное
время со смещением без поля `timezone`. Для явного UTC используй `Z` или
`new DateTimeZone('UTC')`. Имена `GMT`, `Etc/GMT` и `Etc/UTC` SDK приводит к `UTC`.
Если известен момент и нужен город, сначала переведи объект в его пояс через
`setTimezone()`. Момент сохранится.

Для чека из нескольких позиций или перевода с комиссией используй
`$tx->create($lines, $requestId)`. Здесь действует формат API. В каждой позиции
укажи `amount` или `minor` со знаком, а время передай строкой с точностью
до секунды. Один вызов создаёт одну операцию. Передавай от 1 до 150 позиций.
После `array_filter()` применяй `array_values()` к `lines` и `tagIds`,
чтобы они остались списками в JSON.

У `create()` и `update()` есть необязательный аргумент `timezone`.
Он применяется только к переданным значениям `occurredAt`.
Для именованного пояса нужен Drengi 0.9.2 или новее. Используй идентификатор
из `DateTimeZone::listIdentifiers()`, например `Europe/Berlin` или `UTC`.
В Drengi 0.9.2 для числового смещения обязателен `timezone`. Начиная с 0.9.3
можно передать одно смещение. При правке оно заменит ранее записанный пояс.
Чтобы сохранить время и пояс при правке других полей, пропусти `occurredAt`.

- `2026-12-24T16:41:17` без `timezone` использует пояс участника или
  сервисного аккаунта, затем пояс бюджета, затем UTC.
- `2026-12-24T16:41:17Z` задаёт момент в UTC.
- `2026-12-24T01:00:00+01:00` без `timezone` сохраняет местные часы и
  смещение без имени пояса и архивной метки. Это относится и к `+00:00`.
- `2026-10-25T02:30:00+02:00` с `timezone: 'Europe/Podgorica'` задаёт
  первое 02:30 в день перевода часов. Для второго укажи `+01:00`.
  Если смещение не подходит к городу на эту дату, сервер отклонит запись.

Для правки передай прочитанную операцию и изменения нужных позиций.
Клиент возьмёт `expectedVersion` и действие из этой операции.

```php
$transaction = $tx->get($id);
$patch = [['id' => $transaction['lines'][0]['id'], 'note' => 'Обед в дороге']];
$editId = Client::requestId();
// Сохрани $editId, $transaction и $patch перед отправкой.
$updated = $tx->update($transaction, $patch, $editId);
```

После правки перечитай операцию. У позиций будут новые ID.
Для отмены всей операции используй `$tx->void($transaction, $reason, $requestId)`.

У каждого справочника доступны `create($fields, $requestId)`,
`update($item, $fields, $requestId)` и `delete($item, $requestId)`.
Для удаления получи свежую карточку через `get()` и проверь `actions.delete`.
SDK передаст её `ifMatch`. Для объединения дублей сначала вызови
`previewMerge($sourceId, $targetId)`, проверь `impact` и только потом передай
ответ в `merge($preview, $requestId)`. Останется элемент `targetId`.

При создании и правке счёта или папки передай `description` в массиве полей.
Допустимо до 10 000 символов с переносами строк. Чтобы сохранить старый текст,
пропусти поле. Чтобы очистить его, передай пустую строку.

```php
$accounts = $client->accounts();
$card = $accounts->get('card');
$editId = Client::requestId();
// Сохрани UUID и параметры правки до отправки.
$receipt = $accounts->update($card, ['description' => 'Для поездок'], $editId);
```

### Групповая правка времени

Ключу нужны чтение журнала и `transactions:update`. Сначала получи предпросмотр.
Например, `keepInstant` сохраняет момент покупки при смене часового пояса.

```php
$tx = $client->transactions();
$item = $tx->get($id);
$plan = ['rules' => [[
    'id' => $item['id'], 'expectedVersion' => $item['version'],
    'mode' => 'keepInstant', 'targetZone' => 'Europe/Podgorica',
]]];
$preview = $tx->previewTimeChange($plan);
```

Сверь `counts`, `crossings` и время `before` и `after` в позициях `items`.
Если `nextOffset` не равен `null`, повтори предпросмотр с исходным планом,
`previewToken` и `offset` из `nextOffset`. В запрос на применение передай
исходный план без параметров страницы. Сохрани его с токеном и новым UUID.

```php
$confirmed = $plan + ['previewToken' => $preview['previewToken']];
$changeId = Client::requestId();
// Сохрани $changeId и $confirmed.
$receipt = $tx->applyTimeChange($confirmed, $changeId);
```

Для отмены пройди оба шага заново с `['undoVersion' => $receipt['version']]`
и другим UUID. Правила отбора и исключения описаны в
[документации API](https://github.com/DrengiApp/drengi/blob/v0.9.7/docs/14-api.md#правка-времени).

## Ошибки и повторная отправка

- `Drengi\Sdk\ApiException` содержит `status`, `errorCode` и `details`
  с дополнительными полями ошибки. При
  `snapshot_changed` отбрось незавершённую выборку и начни заново.
  При `version_conflict` перечитай карточку, при `preview_changed` повтори
  предпросмотр. Сверь изменения до нового поручения.
- Отсутствие ссылки на закрытый для чтения раздел даёт `insufficient_scope`.
  Отсутствие запрошенного действия в переданной карточке вызывает
  `LogicException`. Для создания чека достаточно `catalog` и
  `transactions:create`, даже если ключ не может читать журнал.
- При `Drengi\Sdk\TransportException` или ошибке сервера запись могла пройти.
  Проверь `$client->requestStatus($requestId)` тем же ключом. Ответ `404`
  возможен и пока запрос ещё обрабатывается. Для повтора сохрани прежние
  ключ, UUID, действие и тело. SDK автоматически запись не повторяет.

В подтверждении операции будет `transactionId`, изменения справочника —
`resource` и `resourceId`, групповой правки времени — `action: timeChange` и
число операций `operations`. Перед обновлением SDK проверь статус незавершённых
запросов. Например, при переходе с 0.1.0 на 0.2.0 именованный пояс стал частью
тела запроса. Повтор вызова с прежними аргументами и UUID может дать
`409 idempotency_conflict`, если тело изменилось. Сохраняй исходные поля запроса.

## Переход с PHP SDK Дребеденег

| Прежний вызов | В Drengi |
|---|---|
| `places()->list()`, `currencies()->list()` | `accounts()->list()`, `assets()->list()` |
| `balance()->list()` | `balances()['items']` |
| `records()->list(RecordQuery::forDateRange($from, $to))` | `transactions()->list(TransactionQuery::forDateRange($from, $to))` |
| `records()->createExpense(...)` | `transactions()->createExpense(...)` с UUID |
| Группировка по идентификатору пары | Одна операция с позициями `lines` и ролями `from`, `to`, `fee` |

При переносе заново сопоставь ID из справочников. Границы периода включают
обе календарные даты в именованном часовом поясе `$from`. Для точного
интервала используй `forInterval()`. При фильтре по счёту операция
приходит целиком. Для оборота этого счёта учитывай только позиции с `matched`
или запрашивай выписку.

## Проверка

В каталоге SDK выполни `composer install` и `composer test`.
Тесты поднимают временный сервер PHP на `127.0.0.1`. Нужны `proc_open` и
локальные соединения. Все данные тестовые, ключ от установки не нужен.

Для интеграционной проверки запусти `bash tests/integration.sh`. Нужны Git,
локальный Docker Compose, cURL и PHP CLI с POSIX. Сценарий скачивает исходники
Drengi 0.9.7. Можно передать путь к репозиторию Drengi с тегом `v0.9.7` первым
аргументом. В обоих случаях проверяется точный коммит, сервер собирается во
временном каталоге. После прогона сценарий удаляет тестовый бюджет, ключи,
контейнеры, тома и собранный образ.

Тест сравнивает успешные вызовы SDK с маршрутами OpenAPI и сверяет имена
параметров журнала. Публичный PNG по `/icons/{token}.png` загружается напрямую
по ссылке и в число методов API v1 не входит.

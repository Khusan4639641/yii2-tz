# Б1 — Demo Pay

Реализован `POST /payment/webhook` с JSON-ответами, HMAC-SHA256, `hash_equals`, транзакцией MySQL и `SELECT FOR UPDATE`. Повтор проверяется до конфликта статуса заказа; конкурентные операции защищены уникальным индексом `(provider, transaction_id)`. Провайдер — `Demo Pay`.

Секрет задаётся переменной окружения `DEMO_PAY_SECRET` и читается через настройки приложения. Для локального PHP-FPM поддерживается файл `.env` по образцу `.env.example`; `.env` исключён из Git. CSRF отключён только для webhook. Тело запроса и секрет не записываются в журнал или отладчик webhook.

Фактически выполненные проверки на `http://project24.local/payment/webhook`:

1. Подпись оригинального примера совпала. Успешная оплата вернула `200 {"ok":true}`: одна операция `Demo Pay`, заказ `paid`, `paid_at` заполнен. Повтор вернул `200` с `duplicate:true`, данные не изменились.
2. Два одинаковых запроса одновременно: оба `200`, только один ответ с `duplicate:true`, в БД одна операция. Перед отправкой удерживалась блокировка заказа, оба запроса находились в работе до её снятия. Один номер операции для двух разных заказов одновременно: `200` и `409`, оплачен только один заказ.
3. Неверная подпись — `403`; некорректный JSON, отсутствующие поля, дробные, строковые и выходящие за диапазон суммы — `400`. GET — `405`, неподдерживаемый Content-Type — `415`. Данные не изменились.
4. Несуществующий заказ — `404`, несовпадение суммы — `422`, отменённый заказ — `409`. Новых операций и изменений заказов нет.
5. Другая операция для оплаченного заказа — `409`. Подписанный запрос со `status != paid` — `200`, без изменений, включая запрос для несуществующего заказа.
6. Ошибка БД при обновлении заказа — `500`: вставка платежа откачена, заказ остался `new` с `paid_at = NULL`. Для проверки добавлялось временное CHECK-ограничение только для тестового номера; после проверки оно удалено.

Тесты используют отдельные заказы со случайными номерами `WH-*` и удаляют свои записи после выполнения. Проверяется неизменность исходных заказов. Миграции и системные настройки не изменялись.

Итог: **8 тестов, 136 проверок — успешно**. Проверка PSR-12 для контроллера, настроек секрета и HTTP-тестов пройдена; синтаксис `config/web.php` проверен.

Запуск:

```bash
vendor/bin/phpunit --bootstrap vendor/autoload.php tests/Integration/PaymentWebhookHttpTest.php
```

## Б2 — Продажи товаров за ноябрь 2026 года

Запрос: `b2/query.sql`. Проверен на MySQL 8.0.46 в отдельном подключении с тремя временными таблицами и данными из ТЗ. Результат до и после добавления индексов одинаков:

| product_id | name | total_qty | revenue | orders_count |
| ---: | --- | ---: | ---: | ---: |
| 1 | Шампунь 250 мл | 4 | 180000 | 3 |
| 3 | Тушь для ресниц | 1 | 120000 | 1 |
| 2 | Крем для рук 50 мл | 4 | 114000 | 2 |
| 4 | Маска для лица | 0 | 0 | 0 |

Фактический EXPLAIN на 4 товарах, 7 заказах и 10 позициях. `rows` — оценка числа читаемых строк на один проход, не фактический счётчик:

| Таблица | type до | key до | rows до | type после | key после | rows после |
| --- | --- | --- | ---: | --- | --- | ---: |
| p | ALL | NULL | 4 | ALL | NULL | 4 |
| <derived2> | ref | <auto_key0> | 2 | ref | <auto_key0> | 2 |
| o | ALL | NULL | 7 | range | idx_orders_status_created_at | 3 |
| oi | ALL | NULL | 10 | ref | idx_order_items_order_product | 1 |

До индексов для `oi` использован hash join. После индексов для `o` указан `Using index`, для `oi` — поиск по `order_id`. Внешняя сортировка (`Using filesort`) и временные результаты остались: индексы не упорядочивают итог по вычисленной выручке и не устраняют группировку по товару.

Для 5 млн заказов и 20 млн позиций:

- `orders(status, created_at)` сначала ограничивает статус, затем диапазон дат. В InnoDB первичный ключ `id` включён во вторичный индекс, поэтому для отбора заказов и соединения этот индекс покрывающий.
- `order_items(order_id, product_id)` позволяет находить позиции отобранного заказа по ведущему `order_id`. `product_id` доступен из индекса, но для `qty` и `price` нужны строки таблицы; группировка только по товару этим индексом не покрывается по порядку.
- Ожидается `o: range / idx_orders_status_created_at`, с оценкой `rows` по числу оплаченных заказов ноября вместо полного чтения заказов; `oi: ref / idx_order_items_order_product`, с оценкой числа позиций одного заказа вместо полного чтения позиций. Среднее по всему набору — 4 позиции на заказ, но оценка оптимизатора зависит от статистики и распределения данных.
- Без индексов возможны полные проходы до 5 млн и 20 млн строк. Оптимизатор может выбрать другой порядок соединения, например чтение `oi` с `eq_ref` к `orders.PRIMARY`. Конкретный план на больших таблицах не измерялся: он зависит от селективности, статистики и стоимости чтения; индексы не гарантируют фиксированные `type`, `key`, `rows`.

Почему не `MONTH(o.created_at) = 11`:

1. Условие включает ноябрь любого года, а нужен только 2026 год.
2. Функция над колонкой не позволяет обычный диапазонный поиск по индексу `created_at` без специального функционального индекса. Полуинтервал `[2026-11-01, 2026-12-01)` сохраняет такой поиск и корректно исключает декабрь.

Подключение с временными таблицами закрыто. Схема и данные постоянных `orders` и `payment_transaction` сравнены до и после проверки — без изменений. Миллионы записей не создавались.

## Б3 — Карточка товара

Создан `b3/ProductCard.vue`: Vue 3, JavaScript, Composition API и `<script setup>`, оформление только классами Tailwind. Выбор объёма, цена, старая цена, скидка и доступность корзины вычисляются из `props.product`; входной объект не изменяется.

Проверено во временном окружении вне проекта:

- Компиляция SFC и производственная сборка Vite с Vue и Tailwind — успешно.
- 43 проверки поведения через Vue Test Utils и jsdom: данные товара, первый доступный объём, блокировка нулевых остатков, `45 000 сум`, зачёркнутая старая цена и `−13%`, смена объёма и цены, замена товара и изменение его id, пустые и отсутствующие варианты, отсутствие всех остатков, изменение остатков, точный payload `add-to-cart` и защита от изменения исходного объекта.
- 6 проверок собранного CSS: ширина 100%, максимум 380px при `lg`, состояния hover, focus-visible и disabled. Реальные браузерные визуальные проверки не выполнялись.

В проект добавлен только компонент и этот раздел отчёта; зависимости и сборочные файлы находятся вне проекта. Б1, Б2 и системные настройки не изменялись.


## Б4. Code Review создания заказа

Разбор основан на предоставленных замечаниях; номера строк относятся к исходному контроллеру работодателя. Фрагменты показывают отдельные исправления, не являются готовым контроллером и не выполнялись. Поля `price_tiyin`, `client_id`, `idempotency_key`, `request_hash`, очередь и класс задания в примерах обозначают необходимые изменения исходного решения; в текущем проекте они не добавлялись.

### 1. Строка 15 — API-ключ в исходном коде

Ключ может попасть в репозиторий, резервные копии и чужие рабочие окружения. Уже опубликованный ключ нужно отозвать и заменить, а не только убрать из файла.

```php
// config/params.php
return [
    'smsApiKey' => getenv('SMS_API_KEY') ?: null,
];

// В коде отправки SMS
$apiKey = Yii::$app->params['smsApiKey'];
if (!is_string($apiKey) || $apiKey === '') {
    throw new RuntimeException('SMS API key is not configured.');
}
```

### 2. Строки 19–20 — персональные данные в логах

Логирование всего `$data` раскрывает телефон, адрес и содержимое заказа всем, у кого есть доступ к журналам. Следует записывать технический результат и идентификатор, исключив автоматическое добавление данных запроса.

```php
Yii::info([
    'event' => 'order_created',
    'order_id' => $order->id,
], 'orders');

// Настройка целевого журнала в components.log.targets
[
    'class' => yii\log\FileTarget::class,
    'categories' => ['orders'],
    'levels' => ['info', 'error'],
    'logVars' => [],
];
```

Нужно также исключить тело запроса из отладчика и других журналов; одно безопасное сообщение не устраняет запись персональных данных другими обработчиками.

### 3. Строки 22–24 — SQL-инъекция через промокод

Прямая подстановка промокода позволяет изменить смысл SQL-запроса и получить или изменить чужие данные в пределах прав подключения. Значение должно передаваться отдельно от текста SQL.

```php
$promo = Yii::$app->db->createCommand(
    'SELECT * FROM {{%promo_codes}} WHERE [[code]] = :code',
    [':code' => $data['promo_code']]
)->queryOne();
```

### 4. Строки 19, 27–28, 33, 39 — отсутствие валидации

Пустая корзина, неверные идентификаторы и отрицательное количество приводят к некорректным заказам и могут увеличить остатки вместо списания. Структуру запроса и каждую позицию нужно проверить до любых записей; формат телефона и ограничения длины согласуются с контрактом API.

```php
if (!is_array($data) || !is_array($data['items'] ?? null) || $data['items'] === []) {
    throw new yii\web\BadRequestHttpException('Cart must not be empty.');
}

$contact = yii\base\DynamicModel::validateData([
    'phone' => $data['phone'] ?? null,
    'address' => $data['address'] ?? null,
], [
    [['phone', 'address'], 'required'],
    [['phone'], 'match', 'pattern' => '/^\+[1-9][0-9]{9,14}$/'],
    [['address'], 'string', 'max' => 500],
]);
if ($contact->hasErrors()) {
    throw new yii\web\BadRequestHttpException('Invalid contact details.');
}

foreach ($data['items'] as $item) {
    if (!is_array($item)) {
        throw new yii\web\BadRequestHttpException('Invalid cart item.');
    }
    $row = yii\base\DynamicModel::validateData([
        'product_id' => $item['product_id'] ?? null,
        'qty' => $item['qty'] ?? null,
    ], [
        [['product_id', 'qty'], 'required'],
        [['product_id', 'qty'], 'integer', 'min' => 1],
    ]);
    if ($row->hasErrors()) {
        throw new yii\web\BadRequestHttpException('Invalid product or quantity.');
    }
}
```

### 5. Строки 26–57 — отсутствие общей транзакции

Без общей транзакции ошибка в середине обработки оставляет заказ без части позиций или списанные остатки без завершённого заказа. Все записи заказа, его позиций и остатков должны фиксироваться вместе; исключение должно выходить из callback, чтобы Yii2 выполнил откат.

Ниже `$order`, `$rows` и `$stockChanges` подготовлены из проверенных данных и серверных цен; таблицы должны использовать InnoDB.

```php
$orderId = Yii::$app->db->transaction(function () use ($order, $rows, $stockChanges) {
    if (!$order->save()) {
        throw new RuntimeException('Order save failed.');
    }
    foreach ($rows as $row) {
        $row->order_id = $order->id;
        if (!$row->save()) {
            throw new RuntimeException('Order item save failed.');
        }
    }
    foreach ($stockChanges as $productId => $qty) {
        $changed = Product::updateAllCounters(
            ['stock' => -$qty],
            ['and', ['id' => $productId], ['>=', 'stock', $qty]]
        );
        if ($changed !== 1) {
            throw new yii\web\ConflictHttpException('Insufficient stock.');
        }
    }
    return $order->id;
});
```

### 6. Строки 30, 41, 46, 57 — игнорируется результат save()

При `false` из-за валидации или отмены сохранения обработка продолжится и может вернуть ложный успех. Каждое сохранение нужно проверять и прерывать общую транзакцию при неудаче.

```php
if (!$order->save()) {
    throw new RuntimeException('Order save failed.');
}
if (!$row->save()) {
    throw new RuntimeException('Order item save failed.');
}
```

Такая же проверка нужна для финального сохранения суммы заказа; списание остатка заменяется атомарным обновлением из п. 11. Полный набор значений и ошибок модели нельзя бездумно отправлять в журнал или ответ клиенту.

### 7. Строки 32, 43, 50, 56 — float для денежных расчётов

Двоичное представление дробей приводит к расхождению сумм и скидок, особенно при суммировании позиций. Все значения нужно хранить в целых тийинах, задать правило округления и проверить переполнение до умножения и сложения.

Здесь цена, количество и процент уже проверены как целые числа; `$subtotal` изначально равен `0`, цена и количество положительны.

```php
$unitPrice = $product->price_tiyin;
if ($qty > intdiv(PHP_INT_MAX, $unitPrice)) {
    throw new OverflowException('Line amount exceeds integer range.');
}
$lineTotal = $qty * $unitPrice;
if ($subtotal > PHP_INT_MAX - $lineTotal) {
    throw new OverflowException('Order amount exceeds integer range.');
}
$subtotal += $lineTotal;

if ($percent < 0 || $percent > 100) {
    throw new InvalidArgumentException('Invalid discount percent.');
}
$percentDiscount = intdiv($subtotal, 100) * $percent
    + intdiv(($subtotal % 100) * $percent + 50, 100);

$thresholdTiyin = 500_000 * 100;
$fixedDiscountTiyin = 25_000 * 100;
$fixedDiscount = $subtotal >= $thresholdTiyin ? $fixedDiscountTiyin : 0;
```

Процентная скидка округляется до ближайшего тийина, половина — вверх; формула избегает переполнения `$subtotal * $percent`. Порог равен 50 000 000 тийинов, фиксированная скидка — 2 500 000 тийинов; порядок и совместимость скидок должны соответствовать правилам задания.

### 8. Строки 33–34 — N+1 при загрузке товаров

`Product::findOne()` внутри цикла создаёт отдельный запрос на каждую позицию и увеличивает задержку и нагрузку на БД. Товары следует загрузить одним запросом до обработки позиций.

```php
$ids = array_values(array_unique(array_column($data['items'], 'product_id')));
$products = Product::find()
    ->where(['id' => $ids])
    ->indexBy('id')
    ->all();
```

### 9. Строки 34–38 — не проверяется существование товара

Для удалённого или вымышленного идентификатора `findOne()` вернёт `null`, и обращение к его свойствам завершится ошибкой. После пакетной загрузки нужно проверить все запрошенные товары до создания позиций.

```php
foreach ($ids as $productId) {
    if (!isset($products[$productId])) {
        throw new yii\web\UnprocessableEntityHttpException('Product not found.');
    }
}
```

Проверка наличия не заменяет проверку остатка и не защищает от последующих конкурентных изменений.

### 10. Строки 40, 43 — цена принимается от клиента

Покупатель может подменить `item.price` и заказать товар по произвольной цене. Цена позиции и итог должны рассчитываться из одного серверного значения, а не из запроса.

```php
$product = $products[$item['product_id']];
$qty = (int) $item['qty'];
$unitPrice = $product->price_tiyin;
$row->product_id = $product->id;
$row->qty = $qty;
$row->price_tiyin = $unitPrice;
```

Расчёт `$unitPrice * $qty` и прибавление к итогу выполняются с проверками из п. 7. Цена фиксируется в позиции заказа как снимок цены на момент оформления.

### 11. Строки 45–46 — конкурентное списание остатков

Два запроса могут прочитать один остаток и оба оформить продажу сверх доступного количества. Списание должно быть условным атомарным UPDATE внутри общей транзакции; повторяющиеся позиции одного товара следует предварительно объединить с проверкой переполнения количества.

```php
$changed = Product::updateAllCounters(
    ['stock' => -$qty],
    ['and', ['id' => $productId], ['>=', 'stock', $qty]]
);
if ($changed !== 1) {
    throw new yii\web\ConflictHttpException('Insufficient stock.');
}
```

Здесь `$qty` — проверенное положительное целое число. СУБД проверяет остаток и уменьшает его в одной операции; при конфликте исключение откатывает и уже созданные позиции заказа.

### 12. Строки 59–61 — синхронная отправка SMS и секрет в URL

Зависший SMS-провайдер задерживает ответ оформления, а ошибка доставки может побудить пользователя повторить уже созданный заказ. Ключ в URL дополнительно попадает в журналы HTTP-прокси и сервера провайдера.

Постановка задания выполняется после успешного commit, вне транзакции заказа:

```php
Yii::$app->queue->push(new SendOrderSmsJob(['orderId' => $orderId]));
```

В обработчике задания телефон и текст получают по заказу, без передачи персональных данных в журнал. Если API поддерживает Bearer-авторизацию, HTTP-вызов выглядит так:

```php
$handle = curl_init('https://sms.example/api/messages');
curl_setopt_array($handle, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 3,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'Authorization: Bearer ' . Yii::$app->params['smsApiKey'],
    ],
    CURLOPT_POSTFIELDS => json_encode($smsPayload, JSON_THROW_ON_ERROR),
]);
$response = curl_exec($handle);
$status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
if ($response === false || $status < 200 || $status >= 300) {
    throw new RuntimeException('SMS delivery failed.');
}
```

У задания должны быть ограниченные повторные попытки; текст ответа провайдера и секрет в исключение не включаются. Для гарантии доставки при сбое между commit и постановкой в очередь нужен transactional outbox: событие сохраняется вместе с заказом, отдельный обработчик передаёт его в очередь; провайдеру по возможности передаётся стабильный ключ операции, чтобы повтор не дублировал SMS.

### 13. Строки 17–63 — отсутствие идемпотентности

Повтор запроса после сетевого сбоя или двойного нажатия создаст второй заказ и повторно спишет остатки. Ключ нужно привязать к аутентифицированному клиенту, защитить уникальным индексом и сравнивать содержимое запроса при каждом повторе.

В исходной схеме потребуются поля `client_id`, `idempotency_key`, `request_hash` и уникальный индекс `(client_id, idempotency_key)`. `$normalizedRequest` ниже — проверенные данные с фиксированным порядком ключей и нормализованными позициями; он включает все влияющие на заказ поля, включая контакты, доставку и промокод.

```php
$clientId = Yii::$app->user->id;
if ($clientId === null) {
    throw new yii\web\UnauthorizedHttpException();
}
$key = Yii::$app->request->headers->get('Idempotency-Key');
if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/', $key)) {
    throw new yii\web\BadRequestHttpException('Invalid Idempotency-Key.');
}
$requestHash = hash('sha256', json_encode($normalizedRequest, JSON_THROW_ON_ERROR));

try {
    $orderId = Yii::$app->db->transaction(function () use ($order, $clientId, $key, $requestHash) {
        $order->client_id = $clientId;
        $order->idempotency_key = $key;
        $order->request_hash = $requestHash;
        if (!$order->save()) {
            throw new RuntimeException('Order save failed.');
        }
        return $order->id;
    });
} catch (yii\db\IntegrityException $exception) {
    if (($exception->errorInfo[1] ?? null) !== 1062) {
        throw $exception;
    }
    $existing = Order::findOne(['client_id' => $clientId, 'idempotency_key' => $key]);
    if ($existing === null) {
        throw $exception;
    }
    if ($existing->request_hash !== $requestHash) {
        throw new yii\web\ConflictHttpException('Idempotency-Key payload mismatch.');
    }
    $orderId = $existing->id;
}
return $this->asJson(['order_id' => $orderId]);
```

Фрагмент показывает резервирование ключа и обработку конкурентного повтора. В рабочем коде создание позиций и списание остатков из п. 5 выполняются в этой же транзакции после сохранения заказа и до `return`; нельзя фиксировать ключ и заказ отдельно от остальной операции. Для нового заказа ключ проверяется только уникальным индексом, без предварительного валидатора `unique`, который способен вернуть `false` вместо ожидаемого исключения при повторе. При конкурентном повторе InnoDB дождётся завершения первой транзакции: после её commit повтор вернёт существующий заказ, после rollback второй запрос сможет создать заказ сам.

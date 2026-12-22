# Тестовое задание Fullstack: Б1–Б4

Репозиторий содержит рабочий проект Yii2 Basic. Задания расположены в `b1/`, `b2/`, `b3/`; Б4 описано ниже. В `b1/` оставлена только миграция платежей для существующей `orders`. Рабочие миграции создания заказов и локальных тестовых данных находятся в `migrations/` и нужны только для нового локального окружения.

## Запуск и проверка

### Зависимости

- Backend: 64-битный PHP 8 с `pdo_mysql`, `mbstring`, JSON и Hash, Yii2 и Composer. Проверено на PHP 8.5.6 и Yii2 2.0.56; использованный шаблон Yii2 Basic требует PHP >= 8.2. Новых PHP-пакетов решение не требует.
- База: MySQL 8, InnoDB, поддержка CHECK-ограничений (MySQL >= 8.0.16). Для Б1 необходима `orders` из ТЗ: `id BIGINT UNSIGNED`, уникальный `number VARCHAR(20)`, `total_tiyin BIGINT`, `status VARCHAR(16) DEFAULT 'new'`, `paid_at DATETIME NULL`, `created_at DATETIME NOT NULL`.
- Frontend: Vue 3 с поддержкой `<script setup>`, Tailwind CSS 3+ и настроенный сборщик SFC. Проверено на Vue 3.5.48, Vite 6.4.6 и Tailwind CSS 4.3.5. Изображение передаётся через `product.image`; файл изображения не входит в компонент.
- PHPUnit, Vue Test Utils и jsdom использовались при разработке, но не нужны для работы решения. PHP-тесты сохранены в `tests/Integration/`; frontend-окружение проверки в репозиторий не включено.

### Б1: интеграция файлов задания в другое Yii2-приложение

1. Перенесите `b1/controllers/PaymentController.php` в `controllers/`, модели из `b1/models/` в `models/`. Пространства имён — `app\controllers` и `app\models`, стандартные для Yii2 Basic. Если в приложении уже есть `Order`, согласуйте поля и связь `getPaymentTransactions()` с существующей моделью вместо безусловной замены.
2. Скопируйте единственную миграцию из `b1/migrations/` в `migrations/demo-pay/`. Подключение `db` должно указывать на тестовую БД с существующей `orders` из ТЗ. Миграция платежей не создаёт и не изменяет заказы.
3. Перенесите оба примера из `b1/config/` в `config/`. В `config/web.php` после объявления `$config` и до `return $config` объедините настройки:

```php
$config = yii\helpers\ArrayHelper::merge(
    $config,
    require __DIR__ . '/payment-webhook.example.php'
);
foreach ($config['components']['log']['targets'] as &$target) {
    $target['logVars'] = [];
}
unset($target);
```

Этот фрагмент рассчитан на массивы настроек логирования стандартного Yii2 Basic. Он меняет параметры существующих целей журнала, а не добавляет второй журнал. Для webhook контроллер отключает сбор данных отладчиком и журналирование SQL. Глобальная CSRF-защита остаётся включённой; отключение действует только для `actionWebhook`.

4. Задайте `DEMO_PAY_SECRET` средствами окружения сервера. Значение должно быть доступно через `getenv()` процессу PHP-FPM и проверочному PHP CLI; `export` в терминале сам по себе не меняет окружение уже запущенного PHP-FPM. Пример настроек читает только переменную окружения, без локального `.env` и без значения секрета в коде.
5. Веб-сервер должен направлять отсутствующие пути в `web/index.php`, а корнем сайта должен быть `web/`. В существующем Yii2-приложении сохраните остальные необходимые маршруты.

Из корня принимающего Yii2-приложения:

```bash
php yii migrate/up --migrationPath=@app/migrations/demo-pay --interactive=0
```

Откат только что применённой миграции платежей и повторное применение:

```bash
php yii migrate/down 1 --migrationPath=@app/migrations/demo-pay --interactive=0
php yii migrate/up --migrationPath=@app/migrations/demo-pay --interactive=0
```

Откат удаляет `payment_transaction` вместе с её данными, оставляя `orders`. Команды рассчитаны на тестовую БД, где последней применена именно эта миграция. Примеры конфигурации не содержат паролей и секретов. Для запуска самого репозитория используйте README.md; следующие шаги интеграции нужны только для переноса Б1 в другое приложение.

### Б1: проверочный HTTP-запрос

В отдельной тестовой БД подготовьте заказ, не затрагивая рабочие данные:

```sql
INSERT INTO orders (number, total_tiyin, status, paid_at, created_at)
VALUES ('CHECK-B1-001', 14999000, 'new', NULL, CURRENT_TIMESTAMP);
```

В терминале задайте `BASE_URL` адресом проверяемого сайта и обеспечьте доступ к той же `DEMO_PAY_SECRET`, что у PHP-FPM. Сформируйте подписанный запрос:

```bash
payload=$(php <<'PHP'
<?php
$secret = getenv('DEMO_PAY_SECRET');
if (!is_string($secret) || $secret === '') {
    fwrite(STDERR, "DEMO_PAY_SECRET is not set\n");
    exit(1);
}
$payload = [
    'transaction_id' => 'CHECK-T-001',
    'order_number' => 'CHECK-B1-001',
    'amount' => 14999000,
    'status' => 'paid',
];
$payload['sign'] = hash_hmac('sha256', implode('|', $payload), $secret);
echo json_encode($payload, JSON_THROW_ON_ERROR);
PHP
)
curl -i -H 'Content-Type: application/json' \
  --data "$payload" "${BASE_URL%/}/payment/webhook"
```

Первый ответ — `200 {"ok":true}`, повтор — `200 {"ok":true,"duplicate":true}`. Проверьте заказ и единственность операции:

```sql
SELECT number, total_tiyin, status, paid_at
FROM orders WHERE number = 'CHECK-B1-001';

SELECT provider, transaction_id, amount, status, COUNT(*) AS operations
FROM payment_transaction
WHERE provider = 'Demo Pay' AND transaction_id = 'CHECK-T-001'
GROUP BY provider, transaction_id, amount, status;
```

Для проверки конкуренции используйте новый тестовый заказ и новый номер операции, пересчитайте подпись и отправьте один payload двумя процессами:

```bash
for attempt in 1 2; do
  curl -sS -H 'Content-Type: application/json' \
    --data "$payload" "${BASE_URL%/}/payment/webhook" &
done
wait
```

Ожидается один обычный успешный ответ и один повтор, одна запись платежа и `paid_at` у заказа. Для проверки ошибок меняйте входные данные и пересчитывайте подпись во всех случаях, кроме проверки неверной подписи. После проверки удалите только созданные тестовые платежи и заказы, сначала платежи.

### Б2 и Б3: использование

- Выполните `b2/query.sql` в БД со схемой и данными задания Б2. Она отличается от схемы заказов Б1: для проверки нужны отдельная БД или временные таблицы в отдельной сессии. Индексы и объяснение плана приведены в разделе Б2.
- Перенесите `b3/ProductCard.vue` в Vue-приложение, подключите Tailwind и включите файл компонента в сканирование классов. Передайте `:product="product"` и обработайте `@add-to-cart`; событие содержит `{ productId, variantId, qty: 1 }`. Компонент не выполняет сетевых запросов.

## Б1 — Demo Pay

`POST /payment/webhook` принимает JSON. Подпись — HMAC-SHA256 строки `transaction_id|order_number|amount|status`, проверка через `hash_equals`. Заказ ищется по `orders.number`, сумма сравнивается с `total_tiyin` без float. Создание платежа `Demo Pay` и установка `paid`/`paid_at` выполняются в одной транзакции с `SELECT FOR UPDATE`. Повтор проверяется до конфликта статуса, уникальный индекс `(provider, transaction_id)` защищает от конкурентных операций.

Фактически выполненные HTTP-проверки в процессе разработки:

1. Подпись оригинального примера совпала. Успешная оплата вернула `200 {"ok":true}`: одна операция `Demo Pay`, заказ `paid`, `paid_at` заполнен. Повтор вернул `200` с `duplicate:true`, данные не изменились.
2. Два одинаковых запроса одновременно: оба `200`, только один ответ с `duplicate:true`, в БД одна операция. Перед отправкой удерживалась блокировка заказа, оба запроса находились в работе до её снятия. Один номер операции для двух разных заказов одновременно: `200` и `409`, оплачен только один заказ.
3. Неверная подпись — `403`; некорректный JSON, отсутствующие поля, дробные, строковые и выходящие за диапазон суммы — `400`. GET — `405`, неподдерживаемый Content-Type — `415`. Данные не изменились.
4. Несуществующий заказ — `404`, несовпадение суммы — `422`, отменённый заказ — `409`. Новых операций и изменений заказов нет.
5. Другая операция для оплаченного заказа — `409`. Подписанный запрос со `status != paid` — `200`, без изменений, включая запрос для несуществующего заказа.
6. Ошибка БД при обновлении заказа — `500`: вставка платежа откачена, заказ остался `new` с `paid_at = NULL`. Для проверки добавлялось временное CHECK-ограничение только для тестового номера; после проверки оно удалено.

Итог: **8 тестов, 136 проверок — успешно**. Использовались изолированные заказы со случайными номерами; после тестов исходные три заказа не изменились, тестовых платежей и временных ограничений не осталось. Оригинальная подпись из ТЗ проверена отдельно. Полное применение, откат и повторное применение миграций проверены; отдельный цикл миграции платежей сохранил схему и данные существующего заказа.

Автоматические проверки Б1 из корня рабочего проекта:

```bash
vendor/bin/phpunit --bootstrap vendor/autoload.php tests/Integration/PaymentSchemaTest.php tests/Integration/PaymentWebhookHttpTest.php
```

Используйте тестовую БД с миграциями и исходными тестовыми заказами. Тесты схемы работают в транзакциях, HTTP-тесты удаляют собственные записи; MySQL не откатывает счётчики AUTO_INCREMENT.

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
| `<derived2>` | ref | `<auto_key0>` | 2 | ref | `<auto_key0>` | 2 |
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

## Б4. Code Review создания заказа

Номера строк относятся к исходному контроллеру работодателя. Фрагменты показывают отдельные исправления, не являются готовым контроллером и не выполнялись. Поля `price_tiyin`, `client_id`, `idempotency_key`, `request_hash`, очередь и класс задания в примерах обозначают необходимые изменения исходного решения; в текущем проекте они не добавлялись.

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

## Проверка структуры репозитория

Рабочее Yii2-приложение сохранено в стандартных каталогах. В `b1/` находятся проверенные копии файлов задания и примеры конфигурации; `b2/`, `b3/` и этот отчёт существуют только в корне. Уникальные материалы из бывшего `submission/` перенесены до его удаления.

После изменения структуры повторно проверены:

- Главная страница — HTTP 200; подключение к MySQL — успешно.
- Б1: обе интеграционные группы — 22 теста, 232 проверки, успешно; исходные строки и счётчики AUTO_INCREMENT восстановлены после тестов.
- Б2: отдельная сессия с временными таблицами — четыре строки совпали с приведённым результатом.
- Б3: 43 проверки поведения и производственная сборка Vite — успешно; зависимости оставлены вне репозитория.

История не переписывалась. В двух прежних коммитах присутствует опубликованный ключ cookie; его значение не приводится. В текущем коде ключ читается из окружения либо игнорируемого локального файла. Удаление значения из текущей версии не очищает старые коммиты; перед внешним развёртыванием требуется новый ключ. Известные секреты БД и webhook в истории не обнаружены.

# База данных Demo Pay

`orders` соответствует SQL работодателя: `id BIGINT UNSIGNED AUTO_INCREMENT`, `number VARCHAR(20)`, `total_tiyin BIGINT`, `status VARCHAR(16) DEFAULT 'new'`, `paid_at DATETIME NULL`, `created_at DATETIME`. Номер заказа уникален (`ux_orders_number`). Модель допускает статусы `new`, `paid`, `canceled`.

`order_number` из запроса соответствует `orders.number`, `amount` — `orders.total_tiyin`. Денежные значения хранятся в тийинах без float/double.

`payment_transaction` хранит:

| Поле | Тип |
| --- | --- |
| `id` | INT AUTO_INCREMENT PRIMARY KEY |
| `provider` | VARCHAR(64) |
| `transaction_id` | VARCHAR(255) |
| `order_id` | BIGINT UNSIGNED |
| `amount` | BIGINT |
| `status` | VARCHAR(32), по умолчанию `pending` |
| `created_at`, `updated_at` | INT, Unix timestamp в секундах |

Все поля платежа обязательны. Уникальный индекс `ux_payment_transaction_provider_transaction_id` защищает пару `(provider, transaction_id)`; одинаковый номер у разных провайдеров допустим. Оба компонента чувствительны к регистру. Webhook записывает провайдера как `Demo Pay`; тесты схемы используют отдельные тестовые значения.

Индекс `idx_payment_transaction_order_id` и внешний ключ `fk_payment_transaction_order_id` связывают платёж с заказом; удаление и обновление ключа заказа ограничены через `RESTRICT`. Для суммы платежа действует `CHECK (amount > 0)`. У `orders` дополнительных CHECK-ограничений нет, согласно исходному SQL.

Модели используют `TimestampBehavior`: у заказа автоматически заполняется только `created_at`, у платежа — обе временные метки. Webhook `/payment/webhook` устанавливает `paid_at` при успешной оплате внутри транзакции вместе с записью платежа.

Миграция `m261222_114301_create_payment_transaction_table` рассчитана на уже существующую `orders` с исходной схемой. Она не создаёт и не изменяет заказы. Миграции создания `orders` и тестовых данных нужны только для локального окружения.

Тестовые данные:

| Номер | Сумма, тийины | Статус |
| --- | ---: | --- |
| B-000123 | 14999000 | new |
| B-000124 | 250000 | new |
| B-000125 | 14999000 | canceled |

У всех заказов `paid_at = NULL`, `created_at` — время применения миграции. Платежи не создаются.

Применение, откат трёх локальных миграций и повторное применение:

```bash
php yii migrate/up --interactive=0
php yii migrate/down 3 --interactive=0
php yii migrate/up --interactive=0
```

Откат удаляет тестовые заказы по номерам, затем таблицы платежей и заказов. Внешний ключ блокирует удаление тестового заказа с платежами.

Интеграционные тесты используют `config/db.php`. Записи создаются внутри транзакций с откатом; счётчики AUTO_INCREMENT не откатываются MySQL:

```bash
vendor/bin/phpunit --bootstrap vendor/autoload.php tests/Integration/PaymentSchemaTest.php
```

Проверка PSR-12; имена классов миграций следуют соглашениям Yii2:

```bash
vendor/bin/phpcs --standard=PSR12 models/Order.php models/PaymentTransaction.php tests/Integration/PaymentSchemaTest.php
vendor/bin/phpcs --standard=PSR12 --exclude=PSR1.Classes.ClassDeclaration,Squiz.Classes.ValidClassName migrations
```

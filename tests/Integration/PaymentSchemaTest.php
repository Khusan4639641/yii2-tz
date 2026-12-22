<?php

declare(strict_types=1);

namespace app\tests\Integration;

use app\models\Order;
use app\models\PaymentTransaction;
use PHPUnit\Framework\TestCase;
use Yii;
use yii\console\Application;
use yii\db\Connection;
use yii\db\Exception;
use yii\db\Transaction;

final class PaymentSchemaTest extends TestCase
{
    private Transaction $transaction;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
        new Application([
            'id' => 'payment-schema-tests',
            'basePath' => dirname(__DIR__, 2),
            'components' => ['db' => require dirname(__DIR__, 2) . '/config/db.php'],
        ]);
    }

    protected function setUp(): void
    {
        $this->transaction = $this->db()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->transaction->rollBack();
    }

    public function testActiveRecordRelationsAndTimestamps(): void
    {
        $order = $this->createOrder();
        $payment = $this->createPayment($order);

        self::assertSame('new', $order->status);
        self::assertNull($order->paid_at);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $order->created_at);
        self::assertSame('pending', $payment->status);
        self::assertGreaterThan(0, $payment->created_at);
        self::assertSame($payment->created_at, $payment->updated_at);
        self::assertSame($order->id, $payment->order->id);
        self::assertSame($payment->id, $order->paymentTransactions[0]->id);

        $payment->updated_at = 1;
        self::assertTrue($payment->save());
        self::assertGreaterThan(1, $payment->updated_at);
    }

    public function testAmountsRemainExactBeyondFloatingPointPrecision(): void
    {
        $amount = 9007199254740993;
        $order = $this->createOrder($amount);
        $payment = $this->createPayment($order);
        $order->refresh();
        $payment->refresh();

        self::assertSame($amount, $order->total_tiyin);
        self::assertSame($amount, $payment->amount);
    }

    public function testModelsRejectFractionalAndNonPositiveAmounts(): void
    {
        $order = $this->createOrder();
        foreach ([0, -1, '1.50', 'invalid'] as $amount) {
            $models = [
                new Order(['number' => 'TEST-INVALID', 'total_tiyin' => $amount]),
                new PaymentTransaction([
                    'provider' => 'demo_pay',
                    'transaction_id' => 'schema-invalid-amount',
                    'order_id' => $order->id,
                    'amount' => $amount,
                ]),
            ];
            foreach ($models as $model) {
                self::assertFalse($model->validate());
                self::assertArrayHasKey($model instanceof Order ? 'total_tiyin' : 'amount', $model->getErrors());
            }
        }
    }

    public function testProviderTransactionPairIsUniqueInModelAndDatabase(): void
    {
        $order = $this->createOrder();
        $payment = $this->createPayment($order);
        $duplicate = new PaymentTransaction([
            'provider' => $payment->provider,
            'transaction_id' => $payment->transaction_id,
            'order_id' => $order->id,
            'amount' => $order->total_tiyin,
        ]);
        self::assertFalse($duplicate->validate());
        self::assertArrayHasKey('transaction_id', $duplicate->getErrors());
        $this->assertDatabaseError(
            fn () => $this->db()->createCommand()->insert('payment_transaction', [
                'provider' => $payment->provider,
                'transaction_id' => $payment->transaction_id,
                'order_id' => $order->id,
                'amount' => $order->total_tiyin,
                'created_at' => time(),
                'updated_at' => time(),
            ])->execute(),
            1062
        );
    }

    public function testTransactionIdsAreCaseSensitive(): void
    {
        $order = $this->createOrder();
        $this->createPayment($order, 'schema-Case');
        $this->createPayment($order, 'schema-case');
        self::assertCount(2, $order->paymentTransactions);
    }

    public function testSameTransactionIdIsAllowedForDifferentProviders(): void
    {
        $order = $this->createOrder();
        $this->createPayment($order, 'T-10001', 'demo_pay');
        $this->createPayment($order, 'T-10001', 'other_provider');
        self::assertCount(2, $order->paymentTransactions);
    }

    public function testOrderNumberIsUniqueInModelAndDatabase(): void
    {
        $order = $this->createOrder();
        $duplicate = new Order(['number' => $order->number, 'total_tiyin' => 100000]);
        self::assertFalse($duplicate->validate());
        self::assertArrayHasKey('number', $duplicate->getErrors());
        $this->assertDatabaseError(fn () => $duplicate->save(false), 1062);
    }

    public function testOrderStatusesAndDatetimeValidation(): void
    {
        $order = $this->createOrder();
        foreach (['new', 'paid', 'canceled'] as $status) {
            $order->status = $status;
            self::assertTrue($order->validate());
        }
        $order->status = 'pending';
        self::assertFalse($order->validate());
        self::assertArrayHasKey('status', $order->getErrors());

        $order->status = 'new';
        $order->paid_at = '2026-12-22 12:00:00';
        self::assertTrue($order->validate());
        $order->paid_at = 'not-a-date';
        self::assertFalse($order->validate());
        self::assertArrayHasKey('paid_at', $order->getErrors());
    }

    public function testOriginalOrderNumbersAndAmounts(): void
    {
        foreach (
            [
            'B-000123' => [14999000, 'new'],
            'B-000124' => [250000, 'new'],
            'B-000125' => [14999000, 'canceled'],
            ] as $number => [$amount, $status]
        ) {
            $order = Order::findOne(['number' => $number]);
            self::assertNotNull($order);
            self::assertSame($amount, $order->total_tiyin);
            self::assertSame($status, $order->status);
            self::assertNull($order->paid_at);
        }
    }

    public function testOrderForeignKeyUsesMatchingUnsignedBigint(): void
    {
        $schema = $this->db()->schema;
        $id = $schema->getTableSchema('orders', true)->columns['id'];
        $orderId = $schema->getTableSchema('payment_transaction', true)->columns['order_id'];
        self::assertSame('bigint', $id->type);
        self::assertTrue($id->unsigned);
        self::assertSame($id->dbType, $orderId->dbType);
        self::assertTrue($orderId->unsigned);

        $order = new Order([
            'number' => 'TEST-BIGINT',
            'total_tiyin' => 14999000,
        ]);
        $order->id = '9223372036854775808';
        self::assertTrue($order->save());
        $order->refresh();
        $payment = $this->createPayment($order);
        $payment->refresh();
        self::assertSame('9223372036854775808', $payment->order_id);
        self::assertSame($order->id, $payment->order->id);
    }

    public function testMissingOrderIsRejectedByModelAndForeignKey(): void
    {
        $order = $this->createOrder();
        $orderId = $order->id;
        $order->delete();
        $payment = new PaymentTransaction([
            'provider' => 'demo_pay',
            'transaction_id' => 'schema-missing-order',
            'order_id' => $orderId,
            'amount' => 100000,
        ]);
        self::assertFalse($payment->validate());
        self::assertArrayHasKey('order_id', $payment->getErrors());
        $this->assertDatabaseError(fn () => $payment->save(false), 1452);
    }

    public function testOrderWithPaymentCannotBeDeleted(): void
    {
        $order = $this->createOrder();
        $this->createPayment($order);
        $this->assertDatabaseError(fn () => $order->delete(), 1451);
        self::assertNotNull(Order::findOne($order->id));
    }

    public function testDatabaseRejectsNonPositiveAmounts(): void
    {
        $order = $this->createOrder();
        $payment = $this->createPayment($order);
        foreach ([0, -1] as $amount) {
            $this->assertDatabaseError(
                fn () => $this->db()->createCommand()->update(
                    'payment_transaction',
                    ['amount' => $amount],
                    ['id' => $payment->id]
                )->execute(),
                3819
            );
        }
    }

    public function testDatabaseRequiresTransactionIdAndOrder(): void
    {
        $order = $this->createOrder();
        $payment = $this->createPayment($order);
        foreach (['provider', 'transaction_id', 'order_id'] as $column) {
            $this->assertDatabaseError(
                fn () => $this->db()->createCommand()->update(
                    'payment_transaction',
                    [$column => null],
                    ['id' => $payment->id]
                )->execute(),
                1048
            );
        }
    }

    private function db(): Connection
    {
        return Yii::$app->db;
    }

    private function createOrder(int $amount = 100000): Order
    {
        static $number = 0;
        $order = new Order([
            'number' => sprintf('TEST-%06d', ++$number),
            'total_tiyin' => $amount,
        ]);
        self::assertTrue($order->save(), json_encode($order->getErrors()));

        $order->refresh();

        return $order;
    }

    private function createPayment(
        Order $order,
        string $transactionId = 'schema-test-transaction',
        string $provider = 'demo_pay'
    ): PaymentTransaction {
        $payment = new PaymentTransaction([
            'provider' => $provider,
            'transaction_id' => $transactionId,
            'order_id' => $order->id,
            'amount' => $order->total_tiyin,
        ]);
        self::assertTrue($payment->save(), json_encode($payment->getErrors()));

        return $payment;
    }

    private function assertDatabaseError(callable $operation, int $expectedCode): void
    {
        try {
            $operation();
            self::fail('Expected a database constraint violation.');
        } catch (Exception $exception) {
            self::assertSame($expectedCode, $exception->errorInfo[1]);
        }
    }
}

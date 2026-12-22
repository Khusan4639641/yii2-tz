<?php

declare(strict_types=1);

namespace app\tests\Integration;

use app\models\Order;
use app\models\PaymentTransaction;
use CurlHandle;
use PHPUnit\Framework\TestCase;
use Yii;
use yii\console\Application;

final class PaymentWebhookHttpTest extends TestCase
{
    private array $orderIds = [];
    private string $prefix;
    private static array $originalOrders;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
        new Application([
            'id' => 'payment-webhook-http-tests',
            'basePath' => dirname(__DIR__, 2),
            'components' => ['db' => require dirname(__DIR__, 2) . '/config/db.php'],
            'params' => require dirname(__DIR__, 2) . '/config/params.php',
        ]);
        self::$originalOrders = Order::find()->orderBy('id')->asArray()->all();
    }

    public static function tearDownAfterClass(): void
    {
        self::assertSame(self::$originalOrders, Order::find()->orderBy('id')->asArray()->all());
    }

    protected function setUp(): void
    {
        $this->prefix = 'WH-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        PaymentTransaction::deleteAll(['order_id' => $this->orderIds]);
        Order::deleteAll(['id' => $this->orderIds]);
    }

    public function testOriginalExampleSignature(): void
    {
        self::assertTrue(hash_equals(
            '4019cedb72b45f746aa0d208c1bafd6ebc381e6ae54514a8bc455eaf924860f5',
            hash_hmac('sha256', 'T-10001|B-000123|14999000|paid', Yii::$app->params['demoPaySecret'])
        ));
    }

    public function testSuccessAndDuplicate(): void
    {
        $order = $this->createOrder();
        $payload = $this->payload($order);
        $this->assertReply($this->send($payload), 200, ['ok' => true]);
        $this->assertPaid($order);
        $payment = PaymentTransaction::findOne(['order_id' => $order->id]);
        self::assertSame('Demo Pay', $payment->provider);
        self::assertSame($payload['transaction_id'], $payment->transaction_id);
        self::assertSame(14999000, $payment->amount);
        self::assertSame('paid', $payment->status);
        self::assertGreaterThan(0, $payment->created_at);
        $before = $this->snapshot($order);
        $this->assertReply($this->send($payload), 200, ['ok' => true, 'duplicate' => true]);
        self::assertSame($before, $this->snapshot($order));
    }

    public function testConcurrentIdenticalRequests(): void
    {
        $order = $this->createOrder();
        $payload = $this->payload($order);
        $responses = $this->sendConcurrently([$payload, $payload], $order);
        self::assertSame([200, 200], array_column($responses, 0));
        $duplicates = array_map(fn ($response) => $response[1]['duplicate'] ?? false, $responses);
        sort($duplicates);
        self::assertSame([false, true], $duplicates);
        $this->assertPaid($order);
    }

    public function testInvalidRequestsDoNotChangeDatabase(): void
    {
        $order = $this->createOrder();
        $before = $this->snapshot($order);
        $payload = $this->payload($order);
        $badSignature = $payload;
        $badSignature['sign'] = str_repeat('0', 64);
        self::assertSame(403, $this->send($badSignature)[0]);
        $badSignature['sign'] = str_repeat('0', 65);
        self::assertSame(403, $this->send($badSignature)[0]);
        foreach (['{', '[]', 'null'] as $raw) {
            self::assertSame(400, $this->sendRaw($raw)[0]);
        }
        foreach (array_keys($payload) as $field) {
            $incomplete = $payload;
            unset($incomplete[$field]);
            self::assertSame(400, $this->send($incomplete)[0]);
        }
        foreach (['14999000', 14999000.5, 0, -1, true, null] as $amount) {
            $invalid = $payload;
            $invalid['amount'] = $amount;
            self::assertSame(400, $this->send($invalid)[0]);
        }
        self::assertSame(400, $this->sendRaw(str_replace('14999000', '14999000.0', json_encode($payload)))[0]);
        self::assertSame(400, $this->sendRaw(str_replace('14999000', '9223372036854775808', json_encode($payload)))[0]);
        self::assertSame(405, $this->sendRaw('', 'GET')[0]);
        self::assertSame(415, $this->sendRaw(json_encode($payload), 'POST', 'text/plain')[0]);
        self::assertSame($before, $this->snapshot($order));
    }

    public function testMissingOrderWrongAmountAndCanceledOrder(): void
    {
        $order = $this->createOrder();
        $canceled = $this->createOrder('canceled');
        $before = [$this->snapshot($order), $this->snapshot($canceled)];
        $missing = $this->payload($order, ['order_number' => $this->prefix . '-404']);
        self::assertSame(404, $this->send($missing)[0]);
        $this->assertReply($this->send($this->payload($order, [
            'order_number' => $this->prefix . '-404',
            'status' => 'failed',
        ])), 200, ['ok' => true]);
        self::assertSame(422, $this->send($this->payload($order, ['amount' => 14999001]))[0]);
        self::assertSame(409, $this->send($this->payload($canceled))[0]);
        self::assertSame($before, [$this->snapshot($order), $this->snapshot($canceled)]);
    }

    public function testPaidOrderConflictAndIgnoredStatus(): void
    {
        $paid = $this->createOrder();
        $new = $this->createOrder();
        $this->assertReply($this->send($this->payload($paid)), 200, ['ok' => true]);
        $before = [$this->snapshot($paid), $this->snapshot($new)];
        self::assertSame(409, $this->send($this->payload($paid, [
            'transaction_id' => $this->prefix . '-different',
        ]))[0]);
        foreach ([$paid, $new] as $order) {
            $this->assertReply($this->send($this->payload($order, ['status' => 'failed'])), 200, ['ok' => true]);
        }
        self::assertSame($before, [$this->snapshot($paid), $this->snapshot($new)]);
    }

    public function testConcurrentTransactionIdCannotPayDifferentOrders(): void
    {
        $first = $this->createOrder();
        $second = $this->createOrder();
        $transactionId = $this->prefix . '-shared';
        $responses = $this->sendConcurrently([
            $this->payload($first, ['transaction_id' => $transactionId]),
            $this->payload($second, ['transaction_id' => $transactionId]),
        ], $first);
        $codes = array_column($responses, 0);
        sort($codes);
        self::assertSame([200, 409], $codes);
        $first->refresh();
        $second->refresh();
        $statuses = [$first->status, $second->status];
        sort($statuses);
        self::assertSame(['new', 'paid'], $statuses);
        self::assertSame(1, (int) PaymentTransaction::find()->where(['order_id' => $this->orderIds])->count());
        $loser = $first->status === 'new' ? $first : $second;
        self::assertNull($loser->paid_at);
        self::assertSame(0, (int) PaymentTransaction::find()->where(['order_id' => $loser->id])->count());
    }

    public function testDatabaseFailureRollsBackPaymentAndOrder(): void
    {
        $order = $this->createOrder();
        $before = $this->snapshot($order);
        $constraint = 'wh_failure_' . bin2hex(random_bytes(4));
        $db = Yii::$app->db;
        $db->createCommand(
            'ALTER TABLE {{%orders}} ADD CONSTRAINT ' . $db->quoteColumnName($constraint)
            . ' CHECK (number <> ' . $db->quoteValue($order->number) . " OR status <> 'paid')"
        )->execute();
        try {
            $this->assertReply($this->send($this->payload($order)), 500, ['error' => 'Payment processing failed']);
            self::assertSame($before, $this->snapshot($order));
        } finally {
            $db->createCommand(
                'ALTER TABLE {{%orders}} DROP CHECK ' . $db->quoteColumnName($constraint)
            )->execute();
        }
    }

    private function createOrder(string $status = 'new'): Order
    {
        $order = new Order([
            'number' => $this->prefix . '-' . (count($this->orderIds) + 1),
            'total_tiyin' => 14999000,
            'status' => $status,
        ]);
        self::assertTrue($order->save());
        $this->orderIds[] = $order->id;
        $order->refresh();
        return $order;
    }

    private function payload(Order $order, array $overrides = []): array
    {
        $payload = array_merge([
            'transaction_id' => $this->prefix . '-T-' . $order->number,
            'order_number' => $order->number,
            'amount' => 14999000,
            'status' => 'paid',
        ], $overrides);
        $payload['sign'] = hash_hmac('sha256', implode('|', $payload), Yii::$app->params['demoPaySecret']);
        return $payload;
    }

    private function send(array $payload): array
    {
        return $this->sendRaw(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function handle(string $body, string $method = 'POST', string $contentType = 'application/json'): CurlHandle
    {
        $handle = curl_init('http://project24.local/payment/webhook');
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROXY => '',
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Content-Type: ' . $contentType],
            CURLOPT_POSTFIELDS => $body,
        ]);
        return $handle;
    }

    private function sendRaw(string $body, string $method = 'POST', string $contentType = 'application/json'): array
    {
        $handle = $this->handle($body, $method, $contentType);
        $response = curl_exec($handle);
        self::assertNotFalse($response, curl_error($handle));
        self::assertStringStartsWith('application/json', curl_getinfo($handle, CURLINFO_CONTENT_TYPE));
        return [curl_getinfo($handle, CURLINFO_RESPONSE_CODE), json_decode($response, true, 512, JSON_THROW_ON_ERROR)];
    }

    private function sendConcurrently(array $payloads, Order $lockedOrder): array
    {
        $transaction = Yii::$app->db->beginTransaction();
        Yii::$app->db->createCommand(
            'SELECT [[id]] FROM {{%orders}} WHERE [[id]] = :id FOR UPDATE',
            [':id' => $lockedOrder->id]
        )->queryScalar();
        $multi = curl_multi_init();
        $handles = [];
        try {
            foreach ($payloads as $payload) {
                $handle = $this->handle(json_encode($payload, JSON_THROW_ON_ERROR));
                $handles[] = $handle;
                curl_multi_add_handle($multi, $handle);
            }
            $until = microtime(true) + 0.2;
            do {
                curl_multi_exec($multi, $running);
                curl_multi_select($multi, 0.01);
            } while (microtime(true) < $until);
            if ($payloads[0] === $payloads[1]) {
                self::assertSame(2, $running);
            }
            $transaction->rollBack();
            do {
                curl_multi_exec($multi, $running);
                if ($running) {
                    curl_multi_select($multi, 0.1);
                }
            } while ($running);
            $responses = [];
            foreach ($handles as $handle) {
                self::assertSame('', curl_error($handle));
                self::assertStringStartsWith('application/json', curl_getinfo($handle, CURLINFO_CONTENT_TYPE));
                $responses[] = [
                    curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
                    json_decode(curl_multi_getcontent($handle), true, 512, JSON_THROW_ON_ERROR),
                ];
            }
            return $responses;
        } finally {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            foreach ($handles as $handle) {
                curl_multi_remove_handle($multi, $handle);
            }
            curl_multi_close($multi);
        }
    }

    private function assertReply(array $response, int $status, array $body): void
    {
        self::assertSame([$status, $body], $response);
    }

    private function snapshot(Order $order): array
    {
        return [
            Order::find()->where(['id' => $order->id])->asArray()->one(),
            PaymentTransaction::find()->where(['order_id' => $order->id])->orderBy('id')->asArray()->all(),
        ];
    }

    private function assertPaid(Order $order): void
    {
        $order->refresh();
        self::assertSame('paid', $order->status);
        self::assertNotNull($order->paid_at);
        self::assertSame(1, (int) PaymentTransaction::find()->where(['order_id' => $order->id])->count());
    }
}

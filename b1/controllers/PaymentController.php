<?php

declare(strict_types=1);

namespace app\controllers;

use app\models\Order;
use app\models\PaymentTransaction;
use JsonException;
use RuntimeException;
use Throwable;
use Yii;
use yii\db\Expression;
use yii\db\IntegrityException;
use yii\web\Controller;
use yii\web\Response;

class PaymentController extends Controller
{
    private const PROVIDER = 'Demo Pay';

    public function beforeAction($action): bool
    {
        if ($action->id === 'webhook') {
            $this->enableCsrfValidation = false;
            Yii::$app->response->format = Response::FORMAT_JSON;
            Yii::$app->db->enableLogging = false;
            Yii::$app->db->enableProfiling = false;
            if (Yii::$app->hasModule('debug')) {
                $debug = Yii::$app->getModule('debug');
                unset(Yii::$app->log->targets['debug']);
                Yii::$app->response->off(Response::EVENT_AFTER_PREPARE, [$debug, 'setDebugHeaders']);
            }
        }

        return parent::beforeAction($action);
    }

    public function actionWebhook(): Response
    {
        $request = Yii::$app->request;
        if (!$request->isPost) {
            Yii::$app->response->headers->set('Allow', 'POST');
            return $this->reply(405, ['error' => 'Method not allowed']);
        }
        if ($request->contentType !== 'application/json') {
            return $this->reply(415, ['error' => 'Content-Type must be application/json']);
        }

        try {
            $payload = json_decode($request->rawBody, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return $this->reply(400, ['error' => 'Invalid JSON']);
        }
        if (!is_object($payload)) {
            return $this->reply(400, ['error' => 'JSON object required']);
        }
        foreach (['transaction_id' => 255, 'order_number' => 20, 'status' => 32, 'sign' => 64] as $field => $max) {
            if (!isset($payload->$field) || !is_string($payload->$field) || trim($payload->$field) === '') {
                return $this->reply(400, ['error' => 'Required fields are missing or invalid']);
            }
            if (mb_strlen($payload->$field) > $max) {
                if ($field === 'sign') {
                    return $this->reply(403, ['error' => 'Invalid signature']);
                }
                return $this->reply(400, ['error' => 'Field length exceeded']);
            }
        }
        if (!isset($payload->amount) || !is_int($payload->amount) || $payload->amount <= 0) {
            return $this->reply(400, ['error' => 'Amount must be a positive integer in tiyin']);
        }

        $secret = Yii::$app->params['demoPaySecret'];
        if (!is_string($secret) || $secret === '') {
            return $this->reply(500, ['error' => 'Payment configuration unavailable']);
        }
        $message = implode('|', [
            $payload->transaction_id,
            $payload->order_number,
            $payload->amount,
            $payload->status,
        ]);
        if (!hash_equals(hash_hmac('sha256', $message, $secret), $payload->sign)) {
            return $this->reply(403, ['error' => 'Invalid signature']);
        }
        if ($payload->status !== 'paid') {
            return $this->reply(200, ['ok' => true]);
        }

        $transaction = null;
        $order = null;
        try {
            $transaction = Yii::$app->db->beginTransaction();
            $order = Order::findBySql(
                'SELECT * FROM {{%orders}} WHERE [[number]] = :number FOR UPDATE',
                [':number' => $payload->order_number]
            )->one();
            if ($order === null) {
                $transaction->rollBack();
                return $this->reply(404, ['error' => 'Order not found']);
            }
            if ($order->total_tiyin !== $payload->amount) {
                $transaction->rollBack();
                return $this->reply(422, ['error' => 'Amount mismatch']);
            }

            $payment = PaymentTransaction::findOne([
                'provider' => self::PROVIDER,
                'transaction_id' => $payload->transaction_id,
            ]);
            if ($payment !== null) {
                $transaction->rollBack();
                return $this->duplicateReply($payment, $order, $payload->amount);
            }
            if ($order->status !== 'new') {
                $transaction->rollBack();
                return $this->reply(409, ['error' => 'Order is already paid or canceled']);
            }

            $payment = new PaymentTransaction([
                'provider' => self::PROVIDER,
                'transaction_id' => $payload->transaction_id,
                'order_id' => $order->id,
                'amount' => $payload->amount,
                'status' => 'paid',
            ]);
            if (!$payment->save(false)) {
                throw new RuntimeException('Payment save failed.');
            }
            $order->status = 'paid';
            $order->paid_at = new Expression('CURRENT_TIMESTAMP');
            if (!$order->save(false, ['status', 'paid_at'])) {
                throw new RuntimeException('Order save failed.');
            }
            $transaction->commit();

            return $this->reply(200, ['ok' => true]);
        } catch (IntegrityException $exception) {
            if ($transaction !== null && $transaction->isActive) {
                $transaction->rollBack();
            }
            if (($exception->errorInfo[1] ?? null) === 1062 && $order !== null) {
                $payment = PaymentTransaction::findOne([
                    'provider' => self::PROVIDER,
                    'transaction_id' => $payload->transaction_id,
                ]);
                if ($payment !== null) {
                    return $this->duplicateReply($payment, $order, $payload->amount);
                }
            }
        } catch (Throwable) {
            if ($transaction !== null && $transaction->isActive) {
                $transaction->rollBack();
            }
        }

        Yii::error('Payment webhook processing failed.', __METHOD__);
        return $this->reply(500, ['error' => 'Payment processing failed']);
    }

    private function duplicateReply(PaymentTransaction $payment, Order $order, int $amount): Response
    {
        if (
            (string) $payment->order_id === (string) $order->id
            && $payment->amount === $amount
            && $payment->status === 'paid'
        ) {
            return $this->reply(200, ['ok' => true, 'duplicate' => true]);
        }

        return $this->reply(409, ['error' => 'Transaction belongs to another payment']);
    }

    private function reply(int $status, array $data): Response
    {
        Yii::$app->response->statusCode = $status;
        return $this->asJson($data);
    }
}

<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveQuery;
use yii\db\ActiveRecord;

/**
 * @property int $id
 * @property string $provider
 * @property string $transaction_id
 * @property int|string $order_id
 * @property int $amount Amount in tiyin.
 * @property string $status
 * @property int $created_at
 * @property int $updated_at
 * @property Order $order
 */
class PaymentTransaction extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%payment_transaction}}';
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['provider', 'transaction_id', 'order_id', 'amount'], 'required'],
            [['provider'], 'string', 'max' => 64],
            [['transaction_id'], 'string', 'max' => 255],
            [['transaction_id'], 'unique', 'targetAttribute' => ['provider', 'transaction_id']],
            [['order_id'], 'integer', 'min' => 1],
            [['amount'], 'integer', 'min' => 1, 'max' => PHP_INT_MAX],
            [['status'], 'default', 'value' => 'pending'],
            [['status'], 'required'],
            [['status'], 'string', 'max' => 32],
            [
                ['order_id'],
                'exist',
                'targetClass' => Order::class,
                'targetAttribute' => ['order_id' => 'id'],
            ],
        ];
    }

    public function getOrder(): ActiveQuery
    {
        return $this->hasOne(Order::class, ['id' => 'order_id']);
    }
}

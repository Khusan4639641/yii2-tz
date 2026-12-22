<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveQuery;
use yii\db\ActiveRecord;
use yii\db\Expression;

/**
 * @property int|string $id
 * @property string $number
 * @property int $total_tiyin Amount in tiyin.
 * @property string $status
 * @property string|null $paid_at
 * @property string $created_at
 * @property PaymentTransaction[] $paymentTransactions
 */
class Order extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%orders}}';
    }

    public function behaviors(): array
    {
        return [
            [
                'class' => TimestampBehavior::class,
                'updatedAtAttribute' => false,
                'value' => new Expression('CURRENT_TIMESTAMP'),
            ],
        ];
    }

    public function rules(): array
    {
        return [
            [['number', 'total_tiyin'], 'required'],
            [['number'], 'string', 'max' => 20],
            [['number'], 'unique'],
            [['total_tiyin'], 'integer', 'min' => 1, 'max' => PHP_INT_MAX],
            [['status'], 'default', 'value' => 'new'],
            [['status'], 'required'],
            [['status'], 'in', 'range' => ['new', 'paid', 'canceled']],
            [['paid_at'], 'default', 'value' => null],
            [['paid_at'], 'datetime', 'format' => 'php:Y-m-d H:i:s'],
        ];
    }

    public function getPaymentTransactions(): ActiveQuery
    {
        return $this->hasMany(PaymentTransaction::class, ['order_id' => 'id']);
    }
}

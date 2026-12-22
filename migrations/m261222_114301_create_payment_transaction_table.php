<?php

use yii\db\Migration;

class m261222_114301_create_payment_transaction_table extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%payment_transaction}}', [
            'id' => $this->primaryKey(),
            'provider' => $this->string(64)->notNull()->append('COLLATE utf8mb4_bin'),
            'transaction_id' => $this->string(255)->notNull()->append('COLLATE utf8mb4_bin'),
            'order_id' => $this->bigInteger()->unsigned()->notNull(),
            'amount' => $this->bigInteger()->notNull(),
            'status' => $this->string(32)->notNull()->defaultValue('pending'),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ], 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

        $this->createIndex(
            'ux_payment_transaction_provider_transaction_id',
            '{{%payment_transaction}}',
            ['provider', 'transaction_id'],
            true
        );
        $this->createIndex('idx_payment_transaction_order_id', '{{%payment_transaction}}', 'order_id');
        $this->addForeignKey(
            'fk_payment_transaction_order_id',
            '{{%payment_transaction}}',
            'order_id',
            '{{%orders}}',
            'id',
            'RESTRICT',
            'RESTRICT'
        );
        $this->addCheck('chk_payment_transaction_amount_positive', '{{%payment_transaction}}', '[[amount]] > 0');
    }

    public function safeDown()
    {
        $this->dropForeignKey('fk_payment_transaction_order_id', '{{%payment_transaction}}');
        $this->dropTable('{{%payment_transaction}}');
    }
}

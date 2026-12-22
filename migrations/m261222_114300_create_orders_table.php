<?php

use yii\db\Migration;

class m261222_114300_create_orders_table extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%orders}}', [
            'id' => $this->bigPrimaryKey()->unsigned(),
            'number' => $this->string(20)->notNull(),
            'total_tiyin' => $this->bigInteger()->notNull(),
            'status' => $this->string(16)->notNull()->defaultValue('new'),
            'paid_at' => $this->dateTime()->null(),
            'created_at' => $this->dateTime()->notNull(),
        ], 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $this->createIndex('ux_orders_number', '{{%orders}}', 'number', true);
    }

    public function safeDown()
    {
        $this->dropTable('{{%orders}}');
    }
}

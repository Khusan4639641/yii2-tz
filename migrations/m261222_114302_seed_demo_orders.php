<?php

use yii\db\Migration;

class m261222_114302_seed_demo_orders extends Migration
{
    public function safeUp()
    {
        $createdAt = date('Y-m-d H:i:s');
        $this->batchInsert('{{%orders}}', ['number', 'total_tiyin', 'status', 'created_at'], [
            ['B-000123', 14999000, 'new', $createdAt],
            ['B-000124', 250000, 'new', $createdAt],
            ['B-000125', 14999000, 'canceled', $createdAt],
        ]);
    }

    public function safeDown()
    {
        $this->delete('{{%orders}}', ['number' => ['B-000123', 'B-000124', 'B-000125']]);
    }
}

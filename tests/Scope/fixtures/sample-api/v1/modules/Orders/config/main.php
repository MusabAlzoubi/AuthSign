<?php
// Hand-written test fixture in the shape of a Yii2 API module config. AuthSign reads it as
// TEXT only; if it were ever included, this line would fail the test.
throw new \RuntimeException('fixture config was executed');
return [
    'modules' => ['orders' => ['class' => 'v1\modules\Orders\Orders']],
    'components' => [
        'db' => ['dsn' => 'mysql:host=db.invalid;dbname=x', 'username' => 'fixture-user', 'password' => 'fixture-not-a-secret'],
        'urlManager' => [
            'rules' => [
                'GET Orders/getPendingItems' => 'orders/item/get-pending-items',
                'GET Orders/removeItem' => 'orders/item/remove-item',
                'GET Orders/closeOrder'=>'orders/order/close-order',
                'GET Orders/getSettings' => 'orders/main/get-settings',
                'GET Orders/stockTransferWarehouse' => 'orders/stock/stock-transfer-warehouse',
                'POST Orders/saveShipment' => 'orders/shipment/save-shipment',
                'GET,POST Orders/both' => 'orders/main/both',
                'GET Orders/item/<id:\d+>' => 'orders/main/item',
                'GET Orders/bad' => 'orders/main/bad route!',
            ],
        ],
    ],
];

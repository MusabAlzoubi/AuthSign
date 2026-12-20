<?php
// Hand-written test fixture in the shape of a Hakeem API module config. AuthSign reads it as
// TEXT only; if it were ever included, this line would fail the test.
throw new \RuntimeException('fixture config was executed');
return [
    'modules' => ['adt' => ['class' => 'v1\modules\ADT\ADT']],
    'components' => [
        'db' => ['dsn' => 'mysql:host=db.invalid;dbname=x', 'username' => 'fixture-user', 'password' => 'fixture-not-a-secret'],
        'urlManager' => [
            'rules' => [
                'GET ADT/getPendingOrders' => 'adt/admission/get-pending-orders',
                'GET orders/removeItem' => 'orders/item/remove-item',
                'GET ADT/cancelOrder'=>'adt/order/cancel-order',
                'GET ADT/getSettings' => 'adt/main/get-settings',
                'GET ADT/dischargeTransferFacility' => 'adt/discharge/discharge-transfer-facility',
                'POST ADT/saveMovment' => 'adt/movement/save-movement',
                'GET,POST ADT/both' => 'adt/main/both',
                'GET ADT/item/<id:\d+>' => 'adt/main/item',
                'GET ADT/bad' => 'adt/main/bad route!',
            ],
        ],
    ],
];

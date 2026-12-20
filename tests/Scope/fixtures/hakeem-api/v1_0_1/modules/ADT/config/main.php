<?php
throw new \RuntimeException('fixture config was executed');
return ['components' => ['urlManager' => ['rules' => [
    'GET orders/removeItem' => 'orders/item/remove-item',
]]]];

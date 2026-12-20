<?php
throw new \RuntimeException('fixture config was executed');
return ['components' => ['urlManager' => ['rules' => [
    'GET Orders/removeItem' => 'orders/item/remove-item',
]]]];

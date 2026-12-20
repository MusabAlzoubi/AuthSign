<?php
throw new \RuntimeException('fixture config was executed');
return ['components' => ['urlManager' => ['rules' => [
    'GET customers/deleteCustomerLink' => 'integration/customer/delete-customer-link',
]]]];

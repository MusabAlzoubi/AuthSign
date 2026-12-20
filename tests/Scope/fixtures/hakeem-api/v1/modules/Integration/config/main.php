<?php
throw new \RuntimeException('fixture config was executed');
return ['components' => ['urlManager' => ['rules' => [
    'GET patients/deletePatientLink' => 'integration/patient/delete-patient-link',
]]]];

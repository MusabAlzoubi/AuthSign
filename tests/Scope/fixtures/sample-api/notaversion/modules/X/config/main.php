<?php
throw new \RuntimeException('fixture config was executed');
return ['components' => ['urlManager' => ['rules' => ['GET X/deleteAll' => 'x/main/delete-all']]]];

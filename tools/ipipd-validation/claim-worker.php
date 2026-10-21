<?php
if (PHP_SAPI !== 'cli' || $argc !== 3) { exit(2); }
require __DIR__.'/operation-prototype.php';
$prototype=new \IpipdValidation\OperationPrototype('sqlite:'.$argv[1]);
echo $prototype->claim($argv[2]) ? '1' : '0';

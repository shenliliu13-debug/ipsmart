<?php
// Wrap the UNMODIFIED native cron entry only to sanitize failure diagnostics.
if(PHP_SAPI!=='cli'||getenv('IPIPD_CRON_FIXTURE')!=='1')exit(2);
try{require 'D:/ipipd-local-validation-runtime/cron-test-20260916/cron/cron.php';}
catch(Throwable $e){
    echo 'NATIVE_CRON_FAILED '.get_class($e).' '.$e->getFile().':'.$e->getLine().PHP_EOL;
    foreach($e->getTrace() as $frame)echo ($frame['file']??'internal').':'.($frame['line']??0).' '.($frame['class']??'').($frame['function']??'').PHP_EOL;
    exit(1);
}

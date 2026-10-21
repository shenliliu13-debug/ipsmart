<?php
// Test-only configuration for the dedicated copied site; never deploy to the main site.
if(realpath(__DIR__)!==realpath('D:/ipipd-local-validation-runtime/cron-test-20260916'))throw new RuntimeException('Wrong fixture root');
if(defined('DATABASE_NAME')){if(DATABASE_NAME!=='ipipd_validation_20260916_130000_c0a001')throw new RuntimeException('Wrong fixture DB');return;}
define('DATABASE_NAME','ipipd_validation_20260916_130000_c0a001');
// Retain native configuration in memory. The already-defined DB name cannot be overwritten.
@include 'D:/ipipd-local-validation-runtime/web-test-20260908/config.php';
if(DATABASE_HOSTNAME!=='127.0.0.1'||(int)DATABASE_PORT!==33571)throw new RuntimeException('Wrong fixture database endpoint');

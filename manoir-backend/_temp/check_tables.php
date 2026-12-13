<?php

use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';

$capsule = new Manager;
$capsule->addConnection([
    'driver' => 'mysql',
    'host' => '127.0.0.1',
    'database' => 'manoir',
    'username' => 'root',
    'password' => '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
]);
$capsule->setAsGlobal();
$capsule->bootEloquent();

$tables = DB::select('SHOW TABLES');
foreach ($tables as $t) {
    echo $t->Tables_in_manoir.PHP_EOL;
}

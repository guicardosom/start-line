<?php

// Adds one account from its own process, for AccountConcurrencyTest. Prints "created" or "taken".

use App\Accounts\AccountRepository;
use App\Kernel;
use Doctrine\DBAL\Connection;

require dirname(__DIR__).'/bootstrap.php';

$kernel = new Kernel('test', true);
$kernel->boot();
$db = $kernel->getContainer()->get('test.service_container')->get(Connection::class);
$id = (new AccountRepository($db))->create($argv[1], 'not-a-real-hash', 'runner');

echo null === $id ? 'taken' : 'created';

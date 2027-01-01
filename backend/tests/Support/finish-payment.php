<?php

// Finishes a payment from its own process, for RegistrationConcurrencyTest. Takes the request
// key, and prints the outcome.
//
// A script and not a console command: a command would let anyone at the console confirm a
// registration that was never paid for.

use App\Accounts\AccountRepository;
use App\Events\EventCatalog;
use App\Events\SpotCounter;
use App\Kernel;
use App\Notifications\Outbox;
use App\Payments\PaymentStore;
use App\Payments\ProviderResult;
use App\Payments\RefundService;
use App\Registration\HoldExpirer;
use App\Registration\RegistrationFinisher;
use App\Shared\RequestIdSubscriber;
use App\Tests\Support\FakePaymentProvider;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;

require dirname(__DIR__).'/bootstrap.php';

$kernel = new Kernel('test', true);
$kernel->boot();
$db = $kernel->getContainer()->get('test.service_container')->get(Connection::class);
$clock = new NativeClock();
$requestIds = new RequestIdSubscriber();
$spots = new SpotCounter($db);
$payments = new PaymentStore($db, $clock, $requestIds);
$finisher = new RegistrationFinisher(
    $db,
    $payments,
    new RefundService($db, $clock, new FakePaymentProvider(), $requestIds, new NullLogger()),
    $spots,
    new HoldExpirer($db, $spots, $clock, new NullLogger()),
    new EventCatalog($db),
    new AccountRepository($db),
    new Outbox($db, $clock, $requestIds),
    $clock,
    new NullLogger(),
);

echo $finisher->finish($payments->findByRequestKey($argv[1]), ProviderResult::Charged)->name;

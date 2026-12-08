<?php

declare(strict_types=1);

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use RemoteMessenger\Tests\TestApplication\Kernel;
use Symfony\Component\Filesystem\Filesystem;

require dirname(__DIR__).'/vendor/autoload.php';

date_default_timezone_set('UTC');

// A fresh schema (including messenger_messages, added by the bundle's schema listener) for each run
foreach (['test', 'approval'] as $env) {
    $kernel = new Kernel($env, true);
    (new Filesystem())->remove($kernel->getCacheDir());
}
$kernel = new Kernel('test', true);
$kernel->boot();
$doctrine = $kernel->getContainer()->get('doctrine');
assert($doctrine instanceof Doctrine\Persistence\ManagerRegistry);
$em = $doctrine->getManager();
assert($em instanceof EntityManagerInterface);
$schemaTool = new SchemaTool($em);
$schemaTool->dropDatabase();
$schemaTool->createSchema($em->getMetadataFactory()->getAllMetadata());
$kernel->shutdown();

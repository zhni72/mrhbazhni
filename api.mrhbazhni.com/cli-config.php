<?php

use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\PhpFile;
use Doctrine\Migrations\DependencyFactory;
use Mrhbazhni\ToursApi\Infrastructure\ConnectionFactory;
use Symfony\Component\Dotenv\Dotenv;

require_once __DIR__.'/vendor/autoload.php';
(new Dotenv())->bootEnv(__DIR__.'/.env');
return DependencyFactory::fromConnection(new PhpFile(__DIR__.'/migrations.php'),
    new ExistingConnection((new ConnectionFactory())->create($_SERVER['API_DATABASE_URL'])));

<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Infrastructure;

use Doctrine\DBAL\{Connection, DriverManager};
use Doctrine\DBAL\Tools\DsnParser;

final class ConnectionFactory
{
    public function create(#[\SensitiveParameter] string $url): Connection
    {
        $params = (new DsnParser(['mysql' => 'pdo_mysql']))->parse($url);
        if (($params['driver'] ?? null) !== 'pdo_mysql') throw new \InvalidArgumentException('Unsupported database driver.');
        $params['charset'] = 'utf8mb4';
        $params['driverOptions'] = [\PDO::ATTR_TIMEOUT => 5];
        return DriverManager::getConnection($params);
    }
}

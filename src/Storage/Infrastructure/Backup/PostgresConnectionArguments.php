<?php

declare(strict_types=1);

namespace App\Storage\Infrastructure\Backup;

use Doctrine\DBAL\Tools\DsnParser;

/**
 * How the PostgreSQL client tools reach the database (ADR 038, "PostgreSQL tools"): host, port, user and password
 * from DATABASE_URL, the database name as the open connection reports it (PostgresTools asks
 * `current_database()`, so the test suffix is respected).
 *
 * The password is only ever returned as PGPASSWORD for the environment, never as an argument.
 */
final readonly class PostgresConnectionArguments
{
    private function __construct(
        private ?string $host,
        private ?int $port,
        private ?string $user,
        private ?string $password,
        private string $database,
    ) {
    }

    public static function fromUrl(string $databaseUrl, string $database): self
    {
        $params = new DsnParser(['postgres' => 'pdo_pgsql', 'postgresql' => 'pdo_pgsql', 'pgsql' => 'pdo_pgsql'])->parse($databaseUrl);

        return new self(
            isset($params['host']) ? (string) $params['host'] : null,
            isset($params['port']) ? (int) $params['port'] : null,
            isset($params['user']) ? (string) $params['user'] : null,
            isset($params['password']) ? (string) $params['password'] : null,
            $database,
        );
    }

    /**
     * The database and server without credentials, for messages.
     */
    public function target(): string
    {
        return sprintf('%s on %s:%d', $this->database, $this->host ?? 'localhost', $this->port ?? 5432);
    }

    /**
     * Arguments for the tools on PATH (BACKUP_PG_TOOLS=local).
     *
     * @return list<string>
     */
    public function local(): array
    {
        $arguments = [];
        if (null !== $this->host) {
            $arguments[] = '--host='.$this->host;
        }
        if (null !== $this->port) {
            $arguments[] = '--port='.$this->port;
        }
        if (null !== $this->user) {
            $arguments[] = '--username='.$this->user;
        }
        $arguments[] = '--dbname='.$this->database;

        return $arguments;
    }

    /**
     * Inside the container the tools connect through the local socket, as the existing scripts do
     * (BACKUP_PG_TOOLS=docker).
     *
     * @return list<string>
     */
    public function docker(): array
    {
        return ['--username='.($this->user ?? 'app'), '--dbname='.$this->database];
    }

    /**
     * @return array<string, string>
     */
    public function passwordEnvironment(): array
    {
        return null === $this->password || '' === $this->password ? [] : ['PGPASSWORD' => $this->password];
    }
}

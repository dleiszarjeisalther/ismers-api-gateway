<?php
declare(strict_types=1);

namespace Ismers\Gateway;

use PDO;

final class ClientRegistry
{
    public function __construct(private readonly PDO $db) {}

    public function find(string $clientId): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM gateway_clients WHERE client_id = :client_id LIMIT 1');
        $statement->execute(['client_id' => $clientId]);
        $client = $statement->fetch();
        if (!$client) return null;
        $client['allowed_audiences'] = json_decode((string) $client['allowed_audiences'], true) ?: [];
        $client['allowed_scopes'] = json_decode((string) $client['allowed_scopes'], true) ?: [];
        return $client;
    }

    public function create(string $clientId, string $secret, array $audiences, array $scopes): void
    {
        $statement = $this->db->prepare(
            "INSERT INTO gateway_clients(client_id,client_secret_hash,allowed_audiences,allowed_scopes,status,revoked_at)
             VALUES(:client_id,:secret,:audiences,:scopes,'active',NULL)"
        );
        $statement->execute([
            'client_id' => $clientId,
            'secret' => password_hash($secret, PASSWORD_DEFAULT),
            'audiences' => json_encode(array_values($audiences), JSON_THROW_ON_ERROR),
            'scopes' => json_encode(array_values($scopes), JSON_THROW_ON_ERROR),
        ]);
    }

    public function rotate(string $clientId, string $secret): bool
    {
        $statement = $this->db->prepare("UPDATE gateway_clients SET client_secret_hash=:secret,status='active',revoked_at=NULL WHERE client_id=:client_id");
        $statement->execute(['secret' => password_hash($secret, PASSWORD_DEFAULT), 'client_id' => $clientId]);
        return $statement->rowCount() > 0;
    }

    public function revoke(string $clientId): bool
    {
        $statement = $this->db->prepare("UPDATE gateway_clients SET status='revoked',revoked_at=NOW() WHERE client_id=:client_id AND status='active'");
        $statement->execute(['client_id' => $clientId]);
        return $statement->rowCount() > 0;
    }
}

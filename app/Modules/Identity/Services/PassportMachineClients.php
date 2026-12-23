<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Contracts\MachineClients;
use App\Modules\Identity\Contracts\MachineCredentials;
use App\Modules\Identity\Contracts\MachineScopes;
use InvalidArgumentException;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;

final readonly class PassportMachineClients implements MachineClients
{
    public function __construct(private ClientRepository $clients) {}

    public function create(string $name, array $scopes): MachineCredentials
    {
        if ($forbidden = array_diff($scopes, MachineScopes::ALL)) {
            throw new InvalidArgumentException('Machine clients cannot hold these scopes: '.implode(', ', $forbidden));
        }

        $client = $this->clients->createClientCredentialsGrantClient($name);
        $secret = (string) $client->plainSecret;

        $client->forceFill(['scopes' => $scopes])->save();

        return new MachineCredentials((string) $client->getKey(), $secret);
    }

    public function revoke(string $clientId): void
    {
        $this->clients->delete(Client::query()->findOrFail($clientId));
    }
}

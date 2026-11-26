<?php

namespace EzHr\Laravel\Console;

use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Http\Connector;
use Illuminate\Console\Command;

class TestConnectionCommand extends Command
{
    protected $signature = 'ezhr:test-connection';

    protected $description = 'Check that the client key and secret key reach your EZ HR organization';

    public function handle(Connector $connector): int
    {
        try {
            $who = $connector->request('GET', '/v1/sdk/whoami');
        } catch (EzHrException $e) {
            $this->components->error($e->getMessage());
            if ($e->errorCode() !== '') {
                $this->line('Code: '.$e->errorCode().($e->requestId() !== '' ? ' · request id: '.$e->requestId() : ''));
            }

            return self::FAILURE;
        }

        $who = is_array($who) ? $who : [];
        $org = is_array($who['organization'] ?? null) ? $who['organization'] : [];
        $key = is_array($who['key'] ?? null) ? $who['key'] : [];
        $perms = is_array($who['permissions'] ?? null) ? $who['permissions'] : [];
        $this->components->info('Connected.');
        $this->components->twoColumnDetail('Organization', (string) ($org['name'] ?? '?').' ('.(string) ($org['slug'] ?? '?').')');
        $this->components->twoColumnDetail('Key', (string) ($key['name'] ?? '?').' · '.(string) ($key['domain'] ?? '?'));
        $this->components->twoColumnDetail('Permissions', (string) count($perms));

        return self::SUCCESS;
    }
}

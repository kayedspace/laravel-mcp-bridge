<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Console;

use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use KayedSpace\McpBridge\Console\Concerns\ReadsInput;
use KayedSpace\McpBridge\Models\McpToken;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;

class PruneTokensCommand extends Command
{
    use ReadsInput;

    protected $signature = 'mcp-bridge:prune-tokens
        {--days=30 : How long a revoked or expired token is kept for the audit trail}
        {--unused-clients= : Also delete the OAuth clients that registered themselves this many days ago and were never used}
        {--pretend : Say what would be deleted, and delete nothing}';

    protected $description = 'Delete the tokens that expired or were revoked long enough ago';

    public function handle(): int
    {
        $unusedClients = $this->option('unused-clients');

        // Asked before anything is deleted. A client is registered moments
        // before its person signs in, so an age under a day, or one that
        // cannot be read, could take it from under them.
        if ($unusedClients !== null && (! is_string($unusedClients) || ! ctype_digit($unusedClients) || (int) $unusedClients < 1)) {
            $this->components->error('--unused-clients takes a whole number of days, 1 or more.');

            return self::INVALID;
        }

        if ($unusedClients !== null && ! class_exists(Passport::class)) {
            $this->components->error('--unused-clients needs laravel/passport, which keeps the OAuth clients.');

            return self::FAILURE;
        }

        $days = max($this->intOption('days', 30), 0);
        $before = Date::now()->subDays($days);
        $pretend = (bool) $this->option('pretend');

        // Kept for a while after they stop working, because an audit entry
        // that names a token nobody can look up explains less.
        $tokens = McpToken::query()
            ->where(fn ($query) => $query
                ->where('revoked_at', '<', $before)
                ->orWhere('expires_at', '<', $before));

        $deleted = $pretend ? $tokens->count() : $tokens->delete();
        $count = is_int($deleted) ? $deleted : 0;
        $verb = $pretend ? 'Would delete' : 'Deleted';

        $this->components->info("{$verb} {$count} tokens that stopped working before {$before->toDateString()}.");

        if ($unusedClients !== null) {
            $before = Date::now()->subDays((int) $unusedClients);
            $count = $this->pruneClients($before, $pretend);

            $this->components->info("{$verb} {$count} OAuth clients registered before {$before->toDateString()} and never used.");
        }

        return self::SUCCESS;
    }

    /**
     * Anyone may register an OAuth client, and each attempt to connect leaves
     * one behind. Passport's own purge deletes tokens and codes, never a
     * client, and nothing on the row says it registered itself: it is known
     * by having no owner, no secret and the authorization code grant.
     */
    private function pruneClients(CarbonInterface $before, bool $pretend): int
    {
        $count = 0;

        $clients = Passport::client()->newQuery()
            ->whereNull('secret')
            ->where('created_at', '<', $before)
            ->whereDoesntHave('tokens')
            ->whereDoesntHave('authCodes')
            ->lazyById();

        /** @var Client&object{id: string|int, name: string} $client */
        foreach ($clients as $client) {
            if (! $client->firstParty() || ! $client->hasGrantType('authorization_code') || $client->hasGrantType('password')) {
                continue;
            }

            if ($pretend) {
                $this->components->twoColumnDetail($client->name, (string) $client->id);
            } else {
                $client->delete();
            }

            $count++;
        }

        return $count;
    }
}

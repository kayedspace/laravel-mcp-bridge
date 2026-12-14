<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Console\Concerns;

use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Eloquent\Model;
use KayedSpace\McpBridge\Models\McpToken;

/**
 * `--as` and `--scopes`, for the commands that answer as a given person:
 * calling a tool and listing what they would see. One place, so the two
 * cannot disagree about who a user is or what a run holds. Needs
 * `ReadsInput` beside it.
 *
 * @mixin Command
 */
trait ActsAsUser
{
    protected function actor(AuthFactory $auth): ?Authenticatable
    {
        $identifier = $this->stringOption('as');
        $provider = $auth->guard()->getProvider();

        // No default: user 1 was a guess that named nobody in an application
        // keyed by UUID, and somebody else in one that was not.
        if ($identifier === null) {
            return null;
        }

        return str_contains($identifier, '@')
            ? $provider->retrieveByCredentials(['email' => $identifier])
            : $provider->retrieveById($identifier);
    }

    /**
     * The scopes this run holds, carried by a token that is never saved.
     *
     * A user loaded from the database holds no token, and the scope check
     * fails closed, so without this every tool that declares a scope, which
     * is every tool outside the route source, refused the one command meant
     * for trying tools out. The token is attached the way the guard attaches
     * a real one, so what the gate sees is what it would see on a connection.
     */
    protected function holdScopes(Authenticatable $actor): void
    {
        if (! method_exists($actor, 'withMcpToken')) {
            $this->components->warn(
                $actor::class.' cannot hold a token, so a tool that declares a scope will refuse this call. '.
                'Add the HasMcpTokens trait to it.',
            );

            return;
        }

        $held = $this->listOption('scopes', ['*']);

        $token = new McpToken;
        $token->forceFill(['name' => 'mcp-bridge:call', 'scopes' => $held]);

        $actor->withMcpToken($token);

        // Who and with what, before any answer, so a refusal is read against
        // the person and scopes it was actually asked about.
        $this->components->twoColumnDetail('Running as', $this->describe($actor));
        $this->components->twoColumnDetail('Scopes held', $held === [] ? 'none' : implode(', ', $held));
    }

    protected function describe(Authenticatable $actor): string
    {
        $id = $actor->getAuthIdentifier();
        $email = $actor instanceof Model ? $actor->getAttribute('email') : null;

        return class_basename($actor).'#'.(is_scalar($id) ? (string) $id : '?')
            .(is_string($email) && $email !== '' ? " ({$email})" : '');
    }
}

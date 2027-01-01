<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Audit;

use Illuminate\Config\Repository;
use KayedSpace\McpBridge\Data\Field;

/**
 * Decides which keys are secrets, and takes them out.
 *
 * One matcher for both directions, because they have to agree: a field masked
 * in the audit and passed through to the agent is still leaked, and the two
 * rules drifting apart is exactly how that happens.
 *
 * Keys are matched loosely, because the field is as likely to be called
 * `new_password` or `api_token` as `password`.
 *
 * Beside the secrets, the withheld names: fields an application keeps from
 * agents without their being secret, such as an address. Loose matching is
 * wrong for those, since `address` would take `billing_address` and
 * `ip_address` with it, so they match exactly. They leave what an agent
 * receives and stay in the audit, which records what was sent rather than
 * what was shown. What an agent sends for a Filament form field so named is
 * the exception: the form treats it as a secret, and so does the audit.
 */
class Redactor
{
    public function __construct(protected Repository $config) {}

    /**
     * What is written down: the key stays, the value does not. An audit trail
     * is read by more people than the application is and lives longer, so a
     * password an agent happened to send must not survive in it, while the
     * fact that one was sent is worth keeping.
     *
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $paths  arguments one tool keeps out of the trail, by exact path
     * @param  list<array-key>  $at  where `$values` sits in the arguments
     * @return array<string, mixed>
     */
    public function mask(array $values, array $paths = [], array $at = []): array
    {
        $masked = [];

        foreach ($values as $key => $value) {
            $name = (string) $key;
            $here = [...$at, $key];

            $masked[$name] = match (true) {
                $this->isSecret($name), $this->isMasked($here, $paths, ! is_array($value) && $value !== null) => '[redacted]',
                is_array($value) => $this->mask($value, $paths, $here),
                default => $value,
            };
        }

        return $masked;
    }

    /**
     * `*` stands for any one key, a list's index or a map's key, and a
     * list's items may also go unstarred, as every field path may:
     * `answers.*.note` and `answers.note` name each answer's note.
     *
     * A single value where an answer belongs is masked as well: a list of one
     * field takes its values bare, and a text can hold the whole answer.
     *
     * @param  list<array-key>  $segments
     * @param  list<string>  $paths
     * @param  bool  $isSingle  whether a value is there that holds no others
     */
    protected function isMasked(array $segments, array $paths, bool $isSingle): bool
    {
        // PHP keeps a name that is a number, such as `123`, as an index, so
        // a path may name each of them or leave it out.
        $unstarred = '/^'.implode('', array_map(fn (int|string $key): string => is_int($key) ? "(?:{$key}\\.)?" : preg_quote("{$key}.", '/'), $segments)).($isSingle ? '/' : '$/D');

        foreach ($paths as $path) {
            $pattern = explode('.', $path);
            $pattern = $isSingle ? array_slice($pattern, 0, count($segments)) : $pattern;
            $starred = count($pattern) === count($segments)
                && array_filter(array_map(fn (string $want, int|string $key): bool => $want !== '*' && $want !== (string) $key, $pattern, $segments)) === [];

            if ($starred || preg_match($unstarred, Field::unstarred($path).'.') === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * What an agent is shown: the key goes too, since naming a secret an
     * agent cannot have only invites it to ask for it another way.
     *
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $withheld  names one tool withholds besides `security.withhold`
     * @param  string  $at  the keys that lead to `$values` in what the agent is shown, without a list's indexes
     * @return array<array-key, mixed>
     */
    public function remove(array $values, array $withheld = [], string $at = ''): array
    {
        $kept = [];

        foreach ($values as $key => $value) {
            $path = is_string($key) ? ($at === '' ? $key : "{$at}.{$key}") : $at;

            if (is_string($key) && ($this->isSecret($key) || $this->isFieldWithheld($key, $withheld, $at))) {
                continue;
            }

            $kept[$key] = is_array($value) ? $this->remove($value, $withheld, $path) : $value;
        }

        return $kept;
    }

    public function isSecret(string $key): bool
    {
        $key = strtolower($key);

        foreach ($this->secrets() as $secret) {
            if (str_contains($key, strtolower($secret))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Exact, by the whole path or by where it ends: `address` names each
     * address and `customer.address` a customer's, whether the answer nests
     * one in the other or, as a Filament field does, says both in one key.
     *
     * @param  list<string>  $also  names one tool withholds besides `security.withhold`
     */
    public function isWithheld(string $path, array $also = []): bool
    {
        foreach ([...$this->withheld(), ...$also] as $name) {
            if ($this->endsIn($path, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a key is withheld, or a name above it that it says itself: a
     * Filament field says in one key what another answer nests, and
     * `customer` takes all of a customer there too.
     *
     * @param  list<string>  $also  names one tool withholds besides `security.withhold`
     * @param  string  $at  the keys that lead to it
     */
    public function isFieldWithheld(string $field, array $also = [], string $at = ''): bool
    {
        foreach (explode('.', $field) as $segment) {
            $at = $at === '' ? $segment : "{$at}.{$segment}";

            if ($this->isWithheld($at, $also)) {
                return true;
            }
        }

        return false;
    }

    /** A `*` is a list's item, which a path never names, or any one key of a map. */
    protected function endsIn(string $path, string $name): bool
    {
        $plain = Field::unstarred($name);

        return $path === $plain
            || str_ends_with($path, '.'.$plain)
            || ($plain !== $name && preg_match('/(?:^|\.)'.str_replace('\*', '[^.]+', preg_quote($name, '/')).'$/', $path) === 1);
    }

    /** @return list<string> */
    protected function withheld(): array
    {
        return array_values(array_filter(
            $this->config->array('mcp-bridge.security.withhold', []),
            'is_string',
        ));
    }

    /** @return list<string> */
    protected function secrets(): array
    {
        return array_values(array_filter(
            $this->config->array('mcp-bridge.security.redact', []),
            'is_string',
        ));
    }
}

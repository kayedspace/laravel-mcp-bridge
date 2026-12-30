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
                $this->isSecret($name), $this->isMasked($here, $paths) => '[redacted]',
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
     * @param  list<array-key>  $segments
     * @param  list<string>  $paths
     */
    protected function isMasked(array $segments, array $paths): bool
    {
        $named = implode('.', array_filter($segments, 'is_string'));

        foreach ($paths as $path) {
            $pattern = explode('.', $path);
            $starred = count($pattern) === count($segments)
                && array_filter(array_map(fn (string $want, int|string $key): bool => $want !== '*' && $want !== (string) $key, $pattern, $segments)) === [];

            if ($starred || Field::unstarred($path) === $named) {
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
     * @return array<array-key, mixed>
     */
    public function remove(array $values, array $withheld = []): array
    {
        $kept = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && ($this->isSecret($key) || $this->isWithheld($key, $withheld))) {
                continue;
            }

            $kept[$key] = is_array($value) ? $this->remove($value, $withheld) : $value;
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
     * Exact, and for a dotted key such as `customer.address` the last
     * segment counts too, because that is how a Filament field names an
     * attribute of a related record.
     *
     * @param  list<string>  $also  names one tool withholds besides `security.withhold`
     */
    public function isWithheld(string $key, array $also = []): bool
    {
        $withheld = [...$this->withheld(), ...$also];
        $dot = strrpos($key, '.');

        return in_array($key, $withheld, true)
            || ($dot !== false && in_array(substr($key, $dot + 1), $withheld, true));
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

<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Filament;

use Filament\Contracts\Plugin;
use Filament\Pages\Page;
use Filament\Panel;
use KayedSpace\McpBridge\Filament\Pages\ManageMcpTokens;
use KayedSpace\McpBridge\Filament\Pages\McpActivity;
use KayedSpace\McpBridge\Filament\Pages\McpTokens;
use KayedSpace\McpBridge\Filament\Widgets\McpConnections;
use Livewire\Livewire;

/**
 * The package as a Filament plugin: a page where a signed-in user issues and
 * revokes their own agent tokens, one where an administrator manages
 * everyone's, and one where they read what agents did, so a token no longer
 * needs an operator at a shell. Each page shows only to whoever its gate
 * allows.
 *
 *     $panel->plugin(McpBridgePlugin::make());
 *
 * `pages()` chooses which, so an application registers only the pages it
 * wants, or its own subclass of one with its hooks overridden, and
 * `issueForOthers(false)` leaves an administrator to see and revoke tokens
 * without issuing one that acts as somebody else.
 */
final class McpBridgePlugin implements Plugin
{
    /** @var list<class-string<Page>> */
    private array $pages = [McpTokens::class, ManageMcpTokens::class, McpActivity::class];

    private bool $issuesForOthers = true;

    public static function make(): self
    {
        return new self;
    }

    /** @param  list<class-string<Page>>  $pages */
    public function pages(array $pages): self
    {
        $this->pages = $pages;

        return $this;
    }

    /** Whether the page with everyone's tokens issues one for somebody else, who it then acts as. */
    public function issueForOthers(bool $condition = true): self
    {
        $this->issuesForOthers = $condition;

        return $this;
    }

    public function issuesForOthers(): bool
    {
        return $this->issuesForOthers;
    }

    public function getId(): string
    {
        return 'mcp-bridge';
    }

    public function register(Panel $panel): void
    {
        $panel->pages($this->pages);

        // By name, so its later requests find it: it sits in the pages'
        // footer rather than among the panel's widgets, where the
        // dashboard would show it too.
        Livewire::component('mcp-bridge-connections', McpConnections::class);
    }

    public function boot(Panel $panel): void {}
}

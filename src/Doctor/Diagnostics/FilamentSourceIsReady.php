<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Doctor\Diagnostics;

use Laravel\Doctor\Results\DiagnosticResult;

class FilamentSourceIsReady extends BridgeDiagnostic
{
    public string $name = 'MCP Filament source is ready';

    public function check(): DiagnosticResult
    {
        $check = $this->checkup->filament();

        return $check === null
            ? DiagnosticResult::skip('The Filament source is off.')
            : $this->outcome([$check], 'Filament resources are read through '.$check->detail.'.');
    }
}

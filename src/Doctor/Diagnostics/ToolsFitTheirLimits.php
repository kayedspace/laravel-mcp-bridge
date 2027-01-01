<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Doctor\Diagnostics;

use Laravel\Doctor\Results\DiagnosticResult;

class ToolsFitTheirLimits extends BridgeDiagnostic
{
    public string $name = 'MCP servers hold no more tools than allowed';

    public function check(): DiagnosticResult
    {
        $checks = $this->checkup->toolLimits();

        return $checks === []
            ? DiagnosticResult::skip('No server sets a limit on its tools.')
            : $this->outcome($checks, 'Every server with a limit holds no more tools than it.');
    }
}

<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Doctor\Diagnostics;

use Laravel\Doctor\Results\DiagnosticResult;

class AuditRowsAreWritten extends BridgeDiagnostic
{
    public string $name = 'MCP audit rows are written';

    public function check(): DiagnosticResult
    {
        $check = $this->checkup->auditFlush();

        return $check === null
            ? DiagnosticResult::skip('No audit row is written after a response.')
            : $this->outcome([$check], 'The middleware that writes audit rows after the response runs on every server.');
    }
}

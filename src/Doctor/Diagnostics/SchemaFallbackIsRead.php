<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Doctor\Diagnostics;

use Laravel\Doctor\Results\DiagnosticResult;

class SchemaFallbackIsRead extends BridgeDiagnostic
{
    public string $name = 'MCP schema fallback is readable';

    public function check(): DiagnosticResult
    {
        $check = $this->checkup->schemaFallback();

        return $check === null
            ? DiagnosticResult::skip('No OpenAPI document fills in the schemas of routes.')
            : $this->outcome([$check], 'The OpenAPI document that fills in the schemas of routes is read.');
    }
}

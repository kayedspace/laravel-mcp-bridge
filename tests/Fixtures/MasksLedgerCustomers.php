<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpOutput;
use KayedSpace\McpBridge\Attributes\McpParam;

#[McpOutput(withhold: ['customer_email'])]
#[McpParam('customer', auditMask: true)]
#[McpAbility('see-customers')]
trait MasksLedgerCustomers {}

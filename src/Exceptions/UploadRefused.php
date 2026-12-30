<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Exceptions;

use RuntimeException;

/**
 * A file the application does not take, for a reason the agent that sent it
 * can do something about. Its message is for the agent; anything else that
 * goes wrong while a file is staged is the server's and stays there.
 */
class UploadRefused extends RuntimeException {}

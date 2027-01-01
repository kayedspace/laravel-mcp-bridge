<?php

declare(strict_types=1);

return [
    // The page behind an upload link, and what a shell is answered.
    'direction' => 'ltr',
    'file' => 'file',

    'open' => [
        'title' => 'Send a file',
        'text' => 'An assistant connected to :app asked for this file.',
        'person' => 'An assistant connected to :app as :person asked for this file.',
        'choose' => 'Choose a file',
        'drop' => 'or drop it here',
        'size' => 'Up to :size',
        'send' => 'Send file',
        'sending' => 'Sending',
        'warning' => 'Send it only if you asked for this link. It takes one file.',
        'failed' => 'The file could not be sent. It may be too large for this server, or the connection was lost.',
    ],

    'invalid' => [
        'title' => 'Send a file',
        'text' => 'This file cannot be used.',
        'size' => 'The file is larger than :size, the most this link takes.',
    ],

    'received' => [
        'title' => 'File received',
        'text' => ':name has arrived. You can close this page and tell the assistant that it is sent.',
    ],

    'used' => [
        'title' => 'This link was used',
        'text' => 'This link takes one file, and that file has arrived. Ask the assistant for a new link to send another.',
    ],

    'ended' => [
        'title' => 'This link has ended',
        'text' => 'This link does not work any more. Ask the assistant for a new one.',
    ],

    'refused' => [
        'title' => 'This link cannot be used',
        'text' => 'This link was made for another account, or that account can no longer send files here.',
    ],
];

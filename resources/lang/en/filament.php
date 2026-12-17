<?php

declare(strict_types=1);

return [
    'tokens' => [
        'title' => 'MCP tokens',
        'columns' => [
            'name' => 'Name',
            'scopes' => 'Scopes',
            'client' => 'Client',
            'last_used_at' => 'Last used at',
            'expires_at' => 'Expires at',
            'revoked_at' => 'Revoked at',
        ],
        'placeholders' => [
            'client' => 'any',
            'never' => 'never',
            'active' => 'active',
        ],
        'actions' => [
            'revoke' => 'Revoke',
            'revoke_description' => 'An agent connected with this token stops at its next request, and work it already queued stops too.',
            'issue' => 'Issue a token',
        ],
        'empty' => [
            'heading' => 'No tokens yet',
            'description' => 'Issue one, and give it only the scopes the agent needs.',
        ],
        'fields' => [
            'name' => 'Name',
            'name_placeholder' => 'Claude',
            'name_help' => 'What this token is for, so it can be told apart later.',
            'client' => 'Client',
            'client_placeholder' => 'claude-code',
            'client_help' => 'Which agent this is for, recorded in the audit trail.',
            'expires_at' => 'Expires at',
            'expires_open_help' => 'Leave empty for a token that never expires, which is a decision rather than a default.',
            'expires_capped_help' => 'Required: tokens here expire, and no later than the maximum this application allows.',
            'scopes' => 'Scopes',
            'scopes_placeholder' => 'courses:read',
            'scopes_help' => 'Give the agent only what it needs. * holds every scope; an empty list holds none, which is enough for tools that declare no scope.',
        ],
        'notifications' => [
            'refused' => 'No token issued',
            'issued' => 'Token issued. It is shown once.',
            'server' => ':name: :url',
        ],
    ],

    'manage' => [
        'title' => 'All MCP tokens',
        'columns' => [
            'owner' => 'Owner',
        ],
        'empty_description' => 'Nobody holds a token yet.',
        'fields' => [
            'user' => 'Person',
            'user_help' => 'Who the agent acts as. Search by email, name or exact id.',
            'level' => 'Level',
            'view' => 'View',
            'change' => 'View and change',
            'no_scope' => 'No scope: only tools that declare none.',
        ],
        'validation' => [
            'no_user' => 'No user matched.',
            'needs_trait' => 'That user model needs the HasMcpTokens trait before it can hold a token.',
            'nothing_granted' => 'This person holds none of the scopes this level grants, so a token would let the agent do nothing.',
        ],
    ],

    'activity' => [
        'title' => 'MCP activity',
        'columns' => [
            'actor' => 'Who',
            'tool' => 'Tool',
            'outcome' => 'Outcome',
            'client' => 'Client',
            'created_at' => 'When',
        ],
        'outcomes' => [
            'allowed' => 'Allowed',
            'refused' => 'Refused',
            'failed' => 'Failed',
        ],
        'unknown' => 'unknown',
        'empty' => [
            'heading' => 'No calls yet',
            'description' => 'Each call an agent makes shows here, allowed, refused or failed.',
        ],
    ],

    'connections' => [
        'heading' => 'OAuth connections',
        'columns' => [
            'client' => 'Client',
            'person' => 'Person',
            'created_at' => 'Connected',
            'last_used' => 'Last used',
            'expires_at' => 'Expires at',
        ],
        'placeholders' => [
            'unknown' => 'unknown',
            'never' => 'never',
        ],
        'revoke_description' => 'The client stops at its next request, and cannot use its refresh token to come back.',
        'empty' => [
            'heading' => 'No OAuth connections',
            'description' => 'A client that signs in with OAuth shows here until its access is revoked or expires.',
        ],
    ],

    'owners' => [
        'deleted' => 'deleted',
    ],
];

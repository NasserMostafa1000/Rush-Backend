<?php

return [
    // D-INDEX public API (AI agent, document checks). The key stays on this server only.
    'base_url' => rtrim((string) env('DINDEX_BASE_URL', 'https://agents.dindex.net'), '/'),
    'api_key' => env('DINDEX_API_KEY'),

    // The token D-INDEX sends when it calls our MCP server (entered in D-INDEX → MCP Servers).
    'mcp_token' => env('DINDEX_MCP_TOKEN'),

    // whsec_… from D-INDEX → Automation; verifies scheduled-task calls and webhooks.
    'signing_secret' => env('DINDEX_SIGNING_SECRET'),

    'voice' => env('DINDEX_VOICE', 'Sulafat'),

    // How long an admin's agent token stays valid (minutes).
    'admin_token_ttl' => (int) env('DINDEX_ADMIN_TOKEN_TTL', 120),

    // Plain-language rules every driver's documents must meet.
    'driver_rules' => [
        'Every identity document and the driving licence must be valid for at least 30 more days.',
        'The driving licence must be a UAE licence that allows driving the vehicle class the driver registered.',
        'The name on every document must be the same person as the driver.',
        'Photos must be clear, of the original document, and show the whole card.',
    ],
];

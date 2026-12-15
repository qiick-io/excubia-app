<?php

declare(strict_types=1);

return [
    'mcp_enabled' => 'excubia.mcp_enabled',
    'subject_provider' => 'users',
    'bind_consent_to_browser' => str_starts_with((string) config('app.url'), 'https://'),
    'cimd' => ['consent_displays_metadata_document_host' => true],
];

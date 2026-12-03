<?php

declare(strict_types=1);

return [
    // The historical Excubia migration already created the context table.
    'migrations_load' => false,

    // Keep the installed retention setting during the transition to the package.
    'retention_days' => env('AI_CONVERSATIONS_RETENTION_DAYS', env('EXCUBIA_AI_CONVERSATION_RETENTION_DAYS', 60)),
];

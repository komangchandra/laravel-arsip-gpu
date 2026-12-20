<?php

return [
    'enabled' => env('DOCUMENT_NOTIFICATIONS_ENABLED', true),
    'signing_turn_enabled' => env('DOCUMENT_SIGNING_NOTIFICATIONS_ENABLED', true),
    'queue' => 'document-emails',
];

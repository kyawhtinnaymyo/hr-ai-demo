<?php

return [
    'url' => env('POLICY_SERVICE_URL', 'http://127.0.0.1:8100'),
    'key' => env('POLICY_SERVICE_KEY'),

    // How many sections to ask for, the lowest similarity to keep, and the longest text to send to the model.
    // min_score is a placeholder: tune it with the policy test set.
    'top_k' => 4,
    'min_score' => 0.30,
    'max_chars' => 900,

    // Demo company names for the portal (HR Lite would read the real company name).
    'company_names' => [1 => 'Demo Co A (com1)', 2 => 'Demo Co B (com2)'],
];

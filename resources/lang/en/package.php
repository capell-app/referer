<?php

declare(strict_types=1);

return [
    'navigation' => 'Referrers',
    'title' => 'Referrers',
    'subtitle' => 'How many visits came from each search engine, social site and other website. Nothing about a single visitor is kept.',
    'demo' => [
        'seeded' => 'Sample referral counts added for :count sites.',
        'production_refused' => 'Sample referral counts replace real visit counts, so they cannot be added in production. Run this on a local or staging copy instead.',
    ],
    'health' => [
        'storage_label' => 'Referrer: counter database table present',
        'storage_passed' => 'Daily, lifetime, and retention-state referrer tables are available.',
        'storage_failed' => 'Referrer counter storage is unavailable.',
        'storage_remediation' => 'Run the Referers package migrations.',
        'middleware_label' => 'Referrer: public visit tracking registered',
        'middleware_passed' => 'The referrer middleware is registered, so pages served from a stored copy are counted too.',
        'middleware_failed' => 'The referrer middleware is not registered.',
        'middleware_remediation' => 'Clear the application bootstrap cache and verify the package is installed.',
        'write_label' => 'Referrer: visit counts writable',
        'write_passed' => 'No recent referrer counter write failure has been recorded.',
        'write_failed' => 'A recent referrer counter write failed; page delivery remains unaffected.',
        'write_remediation' => 'Inspect database connectivity and the application log before retrying collection.',
    ],
];

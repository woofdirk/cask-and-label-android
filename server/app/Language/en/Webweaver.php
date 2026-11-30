<?php

// Cask & Label's own error codes (docs/spec/02-api.md §10), merged with the core's texts.
return [
    'profile_required' => 'Make your profile first.',
    'premium_required' => 'This needs Premium.',
    'not_admin'        => 'Only an admin of this group can do this.',
    'not_a_member'     => 'You are not a member of this group.',
    'invalid_code'     => 'This code is unknown or no longer valid. Ask for a new one.',
    'already_chosen'   => 'You already chose your free group.',
    'bottle_locked'    => 'This bottle can no longer be changed.',
    'bottle_unknown'   => 'This bottle is not known on the server.',
    'scan_limit' => "You've used today's label scans. Try again tomorrow.",
    'scan_timeout' => 'The label scan took too long. Try again.',
    'scan_unavailable' => 'The label scan is not available right now. Try again later.',
];

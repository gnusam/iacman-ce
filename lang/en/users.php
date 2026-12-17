<?php

return [
    'navigation' => 'Users',
    'model' => 'user',
    'plural' => 'users',
    'you' => 'You',
    'fields' => [
        'name' => 'Name',
        'email' => 'Email',
        'password' => 'Password',
        'locale' => 'Language',
        'created_at' => 'Created',
    ],
    'locale' => [
        'auto' => 'Browser',
    ],
    'help' => [
        'password_new' => 'At least :length characters.',
        'password_keep' => 'Leave empty to keep the current password.',
    ],
    'command' => [
        'invalid_email' => 'That is not a valid email address.',
        'unknown' => 'No account has the address :email.',
        'exists' => 'The account :email already exists. Use --reset to give it a new password.',
        'both_sources' => ':variable and :file are both set, keep only one.',
        'file_unreadable' => 'The file named by :file is missing, unreadable or empty.',
        'no_password' => 'No password: set :variable or :file, or run the command in a terminal to be asked for it.',
        'prompt' => 'Password',
        'confirm' => 'Confirm the password',
        'mismatch' => 'The two passwords differ.',
        'too_short' => 'The password must have at least :length characters.',
        'created' => 'Account :email created.',
        'reset' => 'New password set for :email.',
    ],
];

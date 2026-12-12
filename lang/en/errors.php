<?php

return [
    'home' => 'Go to the home page',
    'back' => 'Go back',
    'retry' => 'Try again',
    'retry_in' => 'Try again in :seconds s',
    'code' => 'Error :code',
    'reference' => 'Give this code to an administrator:',

    '401' => [
        'title' => 'Sign in to continue',
        'message' => 'This page is only for signed-in members.',
        'toast' => 'Sign in to continue.',
    ],
    '403' => [
        'title' => 'You do not have access',
        'message' => 'Your account cannot open this page. If it should, ask an administrator.',
        'toast' => 'You do not have permission to do that.',
    ],
    '404' => [
        'title' => 'Page not found',
        'message' => 'There is nothing at :path. The page was moved, deleted, or the address has a typo.',
        'toast' => 'That item no longer exists.',
    ],
    '413' => [
        'title' => 'The file is too large',
        'message' => 'The server did not accept the upload. Choose a smaller file and send it again.',
        'toast' => 'The file is too large. Choose a smaller one.',
    ],
    '419' => [
        'title' => 'The page was open too long',
        'message' => 'For your security the form expired before it was sent. Open it again and send it once more.',
        'toast' => 'The form expired. Send it once more.',
    ],
    '429' => [
        'title' => 'Too many attempts',
        'message' => 'You sent too many requests in a short time. Wait a moment before the next one.',
        'toast' => 'Too many attempts. Wait a moment and try again.',
    ],
    '500' => [
        'title' => 'Something broke on our side',
        'message' => 'The page could not be loaded. The error was saved, and trying again may already work.',
        'toast' => 'That did not work because of a server error. Code for the administrator: :reference',
    ],
    '503' => [
        'title' => 'Closed for maintenance',
        'message' => 'The site is being worked on and will be back soon.',
        'toast' => 'The site is under maintenance. Try again soon.',
    ],
    'updating' => [
        'title' => 'Installing an update',
        'message' => 'The site is usually back within a few minutes. This page reloads by itself.',
    ],
    'banned' => [
        'title' => 'Your address is blocked',
        'message' => 'This site does not accept visits from your IP address.',
    ],
    '4xx' => [
        'title' => 'This request did not work',
        'message' => 'The server could not accept the request. Go to the home page and start again from there.',
    ],
    '5xx' => [
        'title' => 'The server is not answering',
        'message' => 'Something on our side is not available right now. Try again in a minute.',
        'toast' => 'That did not work. Try again in a minute.',
    ],
];

<?php

return [

    /*
     | Whether a converted route still answers to a plain primary key.
     |
     | Rollout happens route by route, and links printed before a route was
     | converted are sitting in open tabs, bookmarks and emailed receipts. While
     | this is true such a link keeps working; turn it off once you are satisfied
     | nothing in the application still prints bare keys, and from then on only
     | tokens are accepted.
     |
     | It is a convenience, not a protection. What may be opened is decided by
     | the ownership middleware, which does not consult this setting.
     */
    'accept_plain_keys' => env('PUBLIC_ID_ACCEPT_PLAIN_KEYS', true),

];

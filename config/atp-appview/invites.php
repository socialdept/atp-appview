<?php

/*
|--------------------------------------------------------------------------
| Invites
|--------------------------------------------------------------------------
|
| With the invites feature listed (Features::invites()) and the gate on,
| an Atmosphere account needs access to sign in and to call the app as a
| viewer. It gets access by redeeming an invite code, from an operator, or
| automatically: users who were already here when the gate went up, and
| accounts on the hosting feature's PDS, which needed a code to sign up.
| Accounts turned away are kept as a waitlist, so an operator can let
| people in a batch at a time.
|
*/

return [
    'gate' => (bool) env('ATP_APPVIEW_INVITES_GATE', false),

    // Users the app already has when the gate goes up are let in.
    'admit_existing' => true,

    // Accounts on the hosting feature's PDS are let in.
    'admit_hosted' => true,

    // Accounts turned away at the gate are recorded as waiting.
    'waitlist' => true,

    // What a code made by the app starts with, then two groups of five
    // letters and digits, as the reference PDS writes its own codes.
    'prefix' => env('ATP_APPVIEW_INVITES_PREFIX'),
];

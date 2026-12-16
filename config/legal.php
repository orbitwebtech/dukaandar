<?php

/*
 * The public legal pages (/privacy-policy, /terms, /data-deletion - resources/views/legal): the business that runs
 * Dukaandar. Set these in .env before the pages are given to Meta (App Review, App settings -> Basic); a value that is
 * not set shows as "(not set)" on the pages.
 */
return [
    'business_name' => env('LEGAL_BUSINESS_NAME'),
    'address' => env('LEGAL_ADDRESS'),
    'email' => env('LEGAL_EMAIL'),
    // the courts / law that apply, e.g. "Surat, Gujarat, India"
    'jurisdiction' => env('LEGAL_JURISDICTION'),
    // change this date whenever the text of a page changes
    'updated' => '15 December 2026',
];

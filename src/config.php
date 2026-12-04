<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

/**
 * Campaign config.php
 *
 * This file exists only as a template for the Campaign settings.
 * It does nothing on its own.
 *
 * Don't edit this file, instead copy it to 'craft/config' as 'campaign.php'
 * and make your changes there to override default settings.
 *
 * Once copied to 'craft/config', this file will be multi-environment aware as
 * well, so you can have different settings groups for each environment, just as
 * you do for 'general.php'
 */

return [
    '*' => [
        // Whether to enable anonymous tracking of opens and clicks
        //'enableAnonymousTracking' => false,

        // Setting to true will save email messages into local files (in storage/runtime/debug/mail) rather than actually sending them
        //'testMode' => false,

        // An API key to use for triggering tasks and notifications (min. 16 characters)
        //'apiKey' => '$CAMPAIGN_API_KEY',

        // Whether one-click unsubscribe headers should be added to emails.
        //'addOneClickUnsubscribeHeaders' => true,

        // Whether contacts are allowed to unsubscribe from all mailing lists through a form
        //'unsubscribeAllFormAllowed' => false,

        // The template to use after unsubscribing from all mailing lists (leave blank for default message template)
        //'unsubscribeAllSuccessTemplate' => null,

        // Whether unsubscribe links in email bodies should require confirmation
        //'requireUnsubscribeConfirmation' => true,

        // The template to use when confirming an unsubscribe request (leave blank for default confirmation template)
        //'unsubscribeConfirmationTemplate' => null,

        // Whether to validate incoming webhook requests using a verification key
        //'validateWebhookRequests' => true,

        // A webhook signing secret provided by MailerSend to validate incoming webhook requests
        //'mailersendWebhookSigningSecret' => '$MAILERSEND_WEBHOOK_SIGNING_SECRET',

        // A webhook signing key provided by Mailgun to validate incoming webhook requests
        //'mailgunWebhookSigningKey' => '$MAILGUN_WEBHOOK_SIGNING_KEY',

        // A webhook verification key provided by SendGrid to validate incoming webhook requests
        //'sendgridWebhookVerificationKey' => '$SENDGRID_WEBHOOK_VERIFICATION_KEY',

        // The allowed IP addresses for incoming webhook requests from Elastic Email
        //'elasticEmailAllowedIpAddresses' => [
        //    '51.91.28.11',
        //    '51.91.28.12',
        //    '51.91.212.23',
        //    '51.83.3.229',
        //    '51.83.3.230',
        //    '51.83.3.191',
        //],

        // The allowed IP addresses for incoming webhook requests from Postmark
        //'postmarkAllowedIpAddresses' => [
        //    '3.134.147.250',
        //    '50.31.156.6',
        //    '50.31.156.77',
        //    '18.217.206.57',
        //],

        // The AJAX origins that should be allowed to access live preview
        //'allowedOrigins' => [
        //    'https://primary-domain.com',
        //],

        // Whether verification emails should be sent via the Craft mailer, instead of the Campaign mailer
        //'sendVerificationEmailsViaCraft' => false,

        // Whether Craft’s email settings should be used for sending Campaign emails
        //'useCraftEmailSettings' => false,

        // The names and emails that sendouts can be sent from
        //'fromNamesEmails' => [
        //    ['Zorro','legend@zorro.com','legend@zorro.com',1],
        //    ['Don Diego','dondiego@zorro.com','',1],
        //],

        // The transport type that should be used
        //'transportType' => 'putyourlightson\sendgrid\mail\SendgridAdapter',

        // The transport type’s settings
        //'transportSettings' => ['apiKey' => '$SENDGRID_API_KEY'],

        // Default notification contact IDs
        //'defaultNotificationContactIds' => [1],

        // Whether to disable link tracking in sendouts (opens will still be tracked, but clicks will not be tracked and links will not be rewritten)
        //'disableLinkTracking' => false,

        // Whether the title field should be shown for sendouts
        //'showSendoutTitleField' => false,

        // The batch size to use for sendout jobs
        //'sendoutJobBatchSize' => 100,

        // The amount of time in seconds to delay between sendout job batches
        //'sendoutJobBatchDelay' => 0,

        // The maximum number of times to attempt sending a sendout to a single contact before failing
        //'maxSendAttempts' => 3,

        // The maximum number of failed attempts to send to contacts that are allowed before failing the entire sendout
        //'maxSendFailuresAllowed' => 1,

        // The maximum number of times to attempt retrying a failed sendout job
        //'maxRetryAttempts' => 10,

        // The amount of time in seconds to reserve a sendout job
        //'sendoutJobTtr' => 300,

        // The priority to give the sendout cache job (the lower the number, the higher the priority)
        //'sendoutJobPriority' => 10,

        // The amount of time in seconds to reserve an import job
        //'importJobTtr' => 300,

        // The priority to give the import job (the lower the number, the higher the priority).
        //'importJobPriority' => 2048,

        // The amount of time in seconds to reserve a sync job
        //'syncJobTtr' => 300,

        // The priority to give the sync job (the lower the number, the higher the priority).
        //'syncJobPriority' => 2048,

        // Enable GeoIP to geolocate contacts by their IP addresses
        //'geoIp' => false,

        // The GeoIP provider ('ipinfoLite' for Lite, 'ipinfoCore' for Core, or 'ipstack')
        //'geoIpProvider' => 'ipinfoLite',

        // The IPinfo API token
        //'ipinfoApiToken' => '$IPINFO_API_TOKEN',

        // The IPstack API key
        //'ipstackApiKey' => '$IPSTACK_API_KEY',

        // Enable reCAPTCHA to protect mailing list subscription forms from bots
        //'reCaptcha' => false,

        // The reCAPTCHA site key
        //'reCaptchaSiteKey' => '$RECAPTCHA_SITE_KEY',

        // The reCAPTCHA secret key
        //'reCaptchaSecretKey' => '$RECAPTCHA_SECRET_KEY',

        // The reCAPTCHA error message
        //'reCaptchaErrorMessage' => 'Your form submission was blocked. Please go back and verify that you are human.',

        // The maximum number of pending contacts to store per email address and mailing list
        //'maxPendingContacts' => 5,

        // The amount of time to wait before purging pending contacts in seconds or as an interval (0 for disabled)
        //'purgePendingContactsDuration' => 0,

        // Extra fields and their operators that should be available to segments
        //'extraSegmentFieldOperators' => [
        //    'mmikkel\incognitofield\fields\IncognitoFieldType' => [
        //        '=' => 'is',
        //        '!=' => 'is not',
        //        'like' => 'contains',
        //        'not like' => 'does not contain',
        //        'like v%' => 'starts with',
        //        'not like v%' => 'does not start with',
        //        'like %v' => 'ends with',
        //        'not like %v' => 'does not end with',
        //    ]
        //],
    ],
];

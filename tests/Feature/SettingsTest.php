<?php

use craft\helpers\App;
use putyourlightson\campaign\Campaign;
use putyourlightson\campaign\helpers\SettingsHelper;
use putyourlightson\campaign\mail\CampaignMailer;
use putyourlightson\campaign\models\SettingsModel;

test('API key validation requires an exact string match', function(mixed $key, bool $expected) {
    $settings = new SettingsModel(['apiKey' => '0e12345678912345']);

    expect($settings->isValidApiKey($key))->toBe($expected);
})->with([
    'valid key' => ['0e12345678912345', true],
    'incorrect key' => ['incorrect-key', false],
    'different numeric string' => ['0e54321987654321', false],
    'boolean' => [true, false],
    'integer' => [0, false],
    'array' => [['0e12345678912345'], false],
    'missing key' => [null, false],
]);

test('API key validation rejects an empty configured key', function() {
    $settings = new SettingsModel(['apiKey' => '']);

    expect($settings->isValidApiKey(''))->toBeFalse();
});

test('Craft email settings can be used for Campaign emails', function() {
    $settings = Campaign::$plugin->settings;
    $useCraftEmailSettings = $settings->useCraftEmailSettings;

    try {
        $settings->useCraftEmailSettings = true;
        $mailSettings = App::mailSettings();
        $site = Craft::$app->getSites()->getCurrentSite();
        $siteOverrides = version_compare(Craft::$app->getVersion(), '5.6.0', '>=') ? $mailSettings->siteOverrides : [];
        $overrides = $siteOverrides[$site->uid] ?? [];
        $fromNameEmail = SettingsHelper::getFromNameEmail($site->id);
        $mailer = Campaign::$plugin->createMailer($settings);

        expect($fromNameEmail)
            ->toBe([
                'name' => App::parseEnv($overrides['fromName'] ?? $mailSettings->fromName) ?? '',
                'email' => App::parseEnv($overrides['fromEmail'] ?? $mailSettings->fromEmail) ?? '',
                'replyTo' => App::parseEnv($overrides['replyToEmail'] ?? $mailSettings->replyToEmail) ?? '',
            ])
            ->and($mailer)
            ->toBeInstanceOf(CampaignMailer::class);
    } finally {
        $settings->useCraftEmailSettings = $useCraftEmailSettings;
    }
});

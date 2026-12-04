<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\campaign\helpers;

use Craft;
use craft\helpers\Json;
use DateTime;
use DeviceDetector\DeviceDetector;
use GuzzleHttp\Exception\GuzzleException;
use putyourlightson\campaign\Campaign;
use putyourlightson\campaign\elements\ContactElement;
use putyourlightson\campaign\records\ContactRecord;
use yii\log\Logger;

/**
 * @since 1.10.0
 */
class ContactActivityHelper
{
    /**
     * @var array|null
     */
    private static ?array $geoIp = null;

    /**
     * @var array|null
     */
    private static ?array $device = null;

    /**
     * Updates contact activity.
     */
    public static function updateContactActivity(ContactElement $contact): void
    {
        // Get contact record
        $contactRecord = ContactRecord::findOne($contact->id);

        $contactRecord->lastActivity = new DateTime();

        // Get GeoIP if enabled
        if (Campaign::$plugin->settings->geoIp) {
            $geoIp = self::getGeoIp();

            // If GeoIP and country exist
            if ($geoIp && !empty($geoIp['countryName'])) {
                $contactRecord->country = $geoIp['countryName'];
                $contactRecord->geoIp = $geoIp;
            }
        }

        // Get device
        $device = self::getDevice();

        if ($device !== null) {
            $contactRecord->device = $device['device'];
            $contactRecord->os = $device['os'];
            $contactRecord->client = $device['client'];
        }

        $contactRecord->save();
    }

    /**
     * Gets geolocation based on IP address.
     */
    public static function getGeoIp(int $timeout = 1): ?array
    {
        if (self::$geoIp !== null) {
            return self::$geoIp;
        }

        $request = Craft::$app->getRequest();
        if ($request->getIsConsoleRequest()) {
            return null;
        }

        $ip = $request->getUserIP();
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $settings = Campaign::$plugin->settings;
        $ipinfoCore = $settings->geoIpProvider === 'ipinfoCore';
        $ipinfo = $ipinfoCore || $settings->geoIpProvider === 'ipinfoLite';
        $apiKey = $ipinfo ? $settings->getIpinfoApiToken() : $settings->getIpstackApiKey();
        if ($apiKey === '') {
            return null;
        }

        $client = Craft::createGuzzleClient([
            'timeout' => $timeout,
            'connect_timeout' => $timeout,
        ]);

        $geoIp = null;
        try {
            $response = $ipinfo
                ? $client->get('https://api.ipinfo.io/' . ($ipinfoCore ? 'lookup/' : 'lite/') . $ip, [
                    'headers' => ['Authorization' => 'Bearer ' . $apiKey],
                    'allow_redirects' => false,
                ])
                : $client->get('https://api.ipstack.com/' . $ip, ['query' => ['access_key' => $apiKey]]);

            if ($response->getStatusCode() == 200) {
                $geoIp = Json::decodeIfJson($response->getBody());
            }
        } catch (GuzzleException) {
            Campaign::$plugin->log('GeoIP lookup failed.', [], Logger::LEVEL_ERROR);

            return null;
        }

        if ($ipinfoCore) {
            $geoIp = $geoIp['geo'] ?? null;
        }

        // If country is empty then return null
        if (!is_array($geoIp) || empty($geoIp['country_code'])) {
            return null;
        }

        if ($ipinfo && !$ipinfoCore) {
            if (empty($geoIp['country'])) {
                return null;
            }

            return self::$geoIp = [
                'countryCode' => $geoIp['country_code'],
                'countryName' => $geoIp['country'],
            ];
        }

        self::$geoIp = [
            'continentCode' => $geoIp['continent_code'] ?? '',
            'continentName' => $geoIp[$ipinfoCore ? 'continent' : 'continent_name'] ?? '',
            'countryCode' => $geoIp['country_code'],
            'countryName' => $geoIp[$ipinfoCore ? 'country' : 'country_name'] ?? '',
            'regionCode' => $geoIp['region_code'] ?? '',
            'regionName' => $geoIp[$ipinfoCore ? 'region' : 'region_name'] ?? '',
            'city' => $geoIp['city'] ?? '',
            'postCode' => $geoIp[$ipinfoCore ? 'postal_code' : 'zip_code'] ?? '',
            'timeZone' => ($ipinfoCore ? $geoIp['timezone'] ?? null : $geoIp['time_zone']['id'] ?? null) ?? '',
        ];

        return self::$geoIp;
    }

    /**
     * Gets device based on user agent provided it is not a bot.
     */
    public static function getDevice(): ?array
    {
        if (self::$device !== null) {
            return self::$device;
        }

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            return null;
        }

        // Must be a string.
        $userAgent = Craft::$app->getRequest()->getUserAgent() ?? '';
        $deviceDetector = new DeviceDetector($userAgent);

        $deviceDetector->parse();

        if ($deviceDetector->isBot()) {
            return null;
        }

        self::$device = [
            'device' => $deviceDetector->getDeviceName(),
            'os' => $deviceDetector->getOs('name'),
            'client' => $deviceDetector->getClient('name'),
        ];

        // Replace unknown values with blank string
        foreach (self::$device as &$value) {
            $value = ($value == DeviceDetector::UNKNOWN) ? '' : $value;
        }

        return self::$device;
    }
}
